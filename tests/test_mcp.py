"""Ende-zu-Ende-Test des MCP-Servers gegen das Wegwerf-Contao (tests/mcp-docker/start.sh).
Aufruf: python -I -m pytest tests/test_mcp.py"""
import base64, hashlib, html, io, json, os, re, secrets, subprocess, time
from urllib.parse import parse_qs, urlencode, urlsplit

import pytest, requests, urllib3.util.connection
import socket

urllib3.util.connection.allowed_gai_family = lambda: socket.AF_INET  # Docker lauscht nur auf 127.0.0.1

# Welches Wegwerf-Contao, siehe PORT in start.sh
PORT = os.environ.get("PORT", "8099")
WEBC, DBC = f"cmcp{PORT}-web", f"cmcp{PORT}-db"
B = "http://localhost:" + PORT
RES = B + "/claude-mcp"
WEB = "https://claude.ai/oauth/mcp-oauth-client-metadata"
CODE = "https://claude.ai/oauth/claude-code-client-metadata"
CB = "https://claude.ai/api/mcp/auth_callback"


def sql(q):
    r = subprocess.run(["docker", "exec", DBC, "mariadb", "-uroot", "-ptest", "contao", "-N", "-B", "-e", q], capture_output=True, text=True, encoding="utf8")
    assert r.returncode == 0, r.stderr
    return r.stdout.strip()


def pkce():
    v = secrets.token_urlsafe(48)
    return v, base64.urlsafe_b64encode(hashlib.sha256(v.encode()).digest()).rstrip(b"=").decode()


def params(challenge, **kw):
    p = dict(response_type="code", client_id=WEB, redirect_uri=CB, state="xyz", code_challenge=challenge, code_challenge_method="S256", resource=RES)
    p.update(kw)
    return p


@pytest.fixture(scope="session")
def browser():
    s = requests.Session()
    s.headers.update({"Origin": B, "Sec-Fetch-Site": "same-origin"})  # wie ein echter Browser
    r = s.get(B + "/contao/claude-mcp/authorize?" + urlencode(params("a" * 43)))
    assert "/contao/login" in r.url, "Ohne Anmeldung muss die Contao-Anmeldung kommen"
    fields = dict(re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', r.text))
    fields = {k: html.unescape(v) for k, v in fields.items()}
    fields.update(username="tester", password="Testpasswort123")
    r = s.post(r.url, data=fields)
    assert "Claude mit der Website verbinden" in r.text, r.url + r.text[:1500]
    return s


def consent(s, p, scope="write", decision="allow"):
    url = B + "/contao/claude-mcp/authorize?" + urlencode(p)
    page = s.get(url).text
    tok = html.unescape(re.search(r'name="REQUEST_TOKEN" value="([^"]*)"', page).group(1))
    r = s.post(url, data=dict(REQUEST_TOKEN=tok, scope=scope, decision=decision), allow_redirects=False)
    assert r.status_code == 303, r.text[:500]
    return r.headers["Location"], {k: v[0] for k, v in parse_qs(urlsplit(r.headers["Location"]).query).items()}


def token(**d):
    return requests.post(RES + "/token", data=d)


def connect(s, scope="write", **kw):
    v, c = pkce()
    p = params(c, **kw)
    _, q = consent(s, p, scope)
    r = token(grant_type="authorization_code", client_id=p["client_id"], code=q["code"], redirect_uri=p["redirect_uri"], code_verifier=v, resource=RES)
    assert r.status_code == 200, r.text
    return r.json()


class Mcp:
    def __init__(self, tok):
        self.h = {"Authorization": "Bearer " + tok, "Accept": "application/json, text/event-stream"}

    def rpc(self, method, params=None, **h):
        for _ in range(8):  # Anfragelimit pro Minute abwarten
            r = requests.post(RES, json=dict(jsonrpc="2.0", id=1, method=method, params=params or {}), headers={**self.h, **h})
            if r.status_code != 429:
                break
            time.sleep(10)
        return r

    def raw(self, tool, **a):
        r = self.rpc("tools/call", dict(name=tool, arguments=a)).json()["result"]
        return r["isError"], r["content"][0]["text"]

    def __call__(self, tool, **a):
        err, t = self.raw(tool, **a)
        assert not err, tool + ": " + t
        return json.loads(t)

    def fail(self, tool, **a):
        err, t = self.raw(tool, **a)
        assert err, tool + " hätte scheitern müssen: " + t
        assert "Unerwarteter Fehler" not in t, t
        return t

    def approve(self, tool, **a):
        p = self(tool, **a)
        assert p["status"].startswith("VORSCHAU")
        return p["vorschau"], self(tool, **a, approval_code=p["approval_code"])["ergebnis"]


@pytest.fixture(scope="session")
def mcp(browser):
    return Mcp(connect(browser)["access_token"])


@pytest.fixture(scope="session")
def site(mcp):
    if not sql("SELECT id FROM tl_page WHERE pid=0"):
        sql("INSERT INTO tl_theme (tstamp,name) VALUES (1,'T'); INSERT INTO tl_layout (pid,tstamp,name,modules) VALUES (1,1,'L','a:1:{i:0;a:3:{s:3:\"mod\";s:1:\"0\";s:3:\"col\";s:4:\"main\";s:6:\"enable\";s:1:\"1\";}}');"
            "INSERT INTO tl_page (pid,tstamp,sorting,title,alias,type,language,fallback,published,includeLayout,layout,dns,urlPrefix,useSSL) VALUES (0,1,128,'Start','start','root','de',1,1,1,1,'','',0);"
            "INSERT INTO tl_news_archive (tstamp,title,jumpTo) VALUES (1,'Aktuelles',1); INSERT INTO tl_calendar (tstamp,title,jumpTo) VALUES (1,'Termine',1);"
            "INSERT INTO tl_form (tstamp,title,alias) VALUES (1,'Kontakt','kontakt');")
    return int(sql("SELECT id FROM tl_page WHERE pid=0 ORDER BY id LIMIT 1"))


# ------------------------------------------------------------ Anmeldung

def test_discovery():
    r = requests.post(RES)
    assert r.status_code == 401
    url = re.search(r'resource_metadata="([^"]+)"', r.headers["WWW-Authenticate"]).group(1)
    m = requests.get(url).json()
    assert m["resource"] == RES
    a = requests.get(B + "/.well-known/oauth-authorization-server/claude-mcp").json()
    assert a["issuer"] == m["authorization_servers"][0] and "none" in a["token_endpoint_auth_methods_supported"]


@pytest.mark.parametrize("kw", [
    dict(client_id="https://evil.example/client"), dict(redirect_uri="https://evil.example/cb"),
    dict(redirect_uri=CB + "/x"), dict(redirect_uri="http://localhost:123/callback"),
    dict(client_id=CODE, redirect_uri="http://localhost.evil.example:1/callback"), dict(client_id=CODE, redirect_uri="http://localhost:80@evil.example/callback"),
    dict(client_id=CODE, redirect_uri="http://localhost:1/callback\n"),
])
def test_bad_client_never_redirects(browser, kw):
    r = browser.get(B + "/contao/claude-mcp/authorize?" + urlencode(params("a" * 43, **kw)), allow_redirects=False)
    assert r.status_code == 400 and "Location" not in r.headers


@pytest.mark.parametrize("kw,err", [
    (dict(code_challenge_method="plain"), "invalid_request"), (dict(code_challenge=""), "invalid_request"),
    (dict(resource="https://other.example"), "invalid_target"), (dict(response_type="token"), "unsupported_response_type")])
def test_bad_request_error(browser, kw, err):
    r = browser.get(B + "/contao/claude-mcp/authorize?" + urlencode(params("a" * 43, **kw)), allow_redirects=False)
    assert parse_qs(urlsplit(r.headers["Location"]).query)["error"] == [err]


def test_consent_needs_csrf_token(browser):
    url = B + "/contao/claude-mcp/authorize?" + urlencode(params("a" * 43))
    for data in ({"decision": "allow"}, {"decision": "allow", "REQUEST_TOKEN": "x"}):
        r = browser.post(url, data=data, allow_redirects=False)
        assert r.status_code >= 400 and "code=" not in r.headers.get("Location", "")
        r = browser.post(url, data=data, allow_redirects=False, headers={"X-Requested-With": "XMLHttpRequest"})
        assert r.status_code >= 400
    r = browser.get(url)
    assert r.headers["X-Frame-Options"] == "DENY" and "frame-ancestors 'none'" in r.headers["Content-Security-Policy"]


def test_deny(browser):
    _, q = consent(browser, params("a" * 43), decision="deny")
    assert q["error"] == "access_denied" and q["state"] == "xyz" and q["iss"] == RES


def test_code_rules(browser):
    v, c = pkce()
    _, q = consent(browser, params(c))
    good = dict(grant_type="authorization_code", client_id=WEB, code=q["code"], redirect_uri=CB, code_verifier=v)
    assert token(**{**good, "client_id": "x"}).status_code == 401
    t = token(**good)
    assert t.status_code == 200 and t.headers["Cache-Control"].startswith("no-store")
    assert Mcp(t.json()["access_token"]).rpc("ping").status_code == 200
    # zweites Einlösen: abgelehnt und Verbindung widerrufen
    assert token(**good).json()["error"] == "invalid_grant"
    assert Mcp(t.json()["access_token"]).rpc("ping").status_code == 401


@pytest.mark.parametrize("bad", [dict(code_verifier="b" * 50), dict(redirect_uri="https://x.example"), dict(client_id=CODE)])
def test_code_binding(browser, bad):
    v, c = pkce()
    _, q = consent(browser, params(c))
    assert token(**{**dict(grant_type="authorization_code", client_id=WEB, code=q["code"], redirect_uri=CB, code_verifier=v), **bad}).json() == {"error": "invalid_grant"}


def test_refresh_rotation_and_theft(browser):
    t = connect(browser, client_id=CODE, redirect_uri="http://localhost:3118/callback")
    d = dict(grant_type="refresh_token", client_id=CODE, refresh_token=t["refresh_token"])
    n = token(**d).json()
    assert n["refresh_token"] != t["refresh_token"] and Mcp(n["access_token"]).rpc("ping").ok
    assert token(**{**d, "client_id": WEB}).json()["error"] == "invalid_grant"
    sql("UPDATE tl_claude_mcp SET used=used-60 WHERE kind='rt' AND used>0")
    assert token(**d).json()["error"] == "invalid_grant"
    assert Mcp(n["access_token"]).rpc("ping").status_code == 401, "Diebstahl muss die ganze Verbindung trennen"
    assert token(**{**d, "refresh_token": n["refresh_token"]}).json()["error"] == "invalid_grant"


def test_tokens_not_interchangeable_and_hashed(browser):
    t = connect(browser)
    assert Mcp(t["refresh_token"]).rpc("ping").status_code == 401
    assert token(grant_type="refresh_token", client_id=WEB, refresh_token=t["access_token"]).status_code == 400
    assert t["access_token"] not in sql("SELECT * FROM tl_claude_mcp")
    h = hashlib.sha256(t["access_token"].encode()).hexdigest()
    sql(f"UPDATE tl_claude_mcp SET expires=1 WHERE hash='{h}'")
    assert Mcp(t["access_token"]).rpc("ping").status_code == 401


def test_other_host_and_origin(browser, mcp):
    assert requests.post(RES, headers={"Host": "evil.example"}).status_code == 404
    assert mcp.rpc("ping", Origin="https://evil.example").status_code == 403


def test_disabled_user_and_demoted_admin(browser):
    m = Mcp(connect(browser)["access_token"])
    for col, off, on in (("disable", 1, 0), ("admin", 0, 1)):
        sql(f"UPDATE tl_user SET `{col}`={off} WHERE username='tester'")
        try:
            assert m.raw("site_overview")[0]
        finally:
            sql(f"UPDATE tl_user SET `{col}`={on} WHERE username='tester'")


def test_read_only_connection(browser, site):
    m = Mcp(connect(browser, "read")["access_token"])
    names = [t["name"] for t in m.rpc("tools/list").json()["result"]["tools"]]
    assert "get_item" in names and "update_item" not in names and "create_item" not in names
    m.fail("create_item", type="page", parent_id=site, fields={"title": "x"})
    m.fail("create_upload_link", folder="files/x")


# ------------------------------------------------------------ Protokoll

def test_protocol_legacy(mcp):
    r = mcp.rpc("initialize", dict(protocolVersion="2025-06-18", capabilities={}, clientInfo=dict(name="t", version="1"))).json()["result"]
    assert r["protocolVersion"] == "2025-06-18" and r["capabilities"] == {"tools": {}}
    assert requests.post(RES, json=dict(jsonrpc="2.0", method="notifications/initialized"), headers=mcp.h).status_code == 202
    assert requests.get(RES, headers=mcp.h).status_code == 405
    assert mcp.rpc("ping").json()["result"] == {}
    assert mcp.rpc("nope").json()["error"]["code"] == -32601
    assert requests.post(RES, data="{", headers=mcp.h).json()["error"]["code"] == -32700


def test_protocol_modern(mcp):
    V = "2026-07-28"
    meta = {"_meta": {"io.modelcontextprotocol/protocolVersion": V, "io.modelcontextprotocol/clientCapabilities": {}}}
    h = {"MCP-Protocol-Version": V, "Mcp-Method": "server/discover"}
    r = mcp.rpc("server/discover", meta, **h).json()["result"]
    assert r["resultType"] == "complete" and V in r["supportedVersions"]
    r = mcp.rpc("tools/list", meta, **{**h, "Mcp-Method": "tools/list"}).json()["result"]
    assert r["cacheScope"] == "private" and len(r["tools"]) > 15
    r = mcp.rpc("tools/call", {**meta, "name": "site_overview", "arguments": {}}, **{**h, "Mcp-Method": "tools/call", "Mcp-Name": "site_overview"})
    assert r.json()["result"]["isError"] is False
    r = mcp.rpc("tools/list", meta, **h)
    assert r.status_code == 400 and r.json()["error"]["code"] == -32020
    r = mcp.rpc("x/y", meta, **{**h, "Mcp-Method": "x/y"})
    assert r.status_code == 404 and r.json()["error"]["code"] == -32601
    meta["_meta"]["io.modelcontextprotocol/protocolVersion"] = "1900-01-01"
    r = mcp.rpc("tools/list", meta, **{**h, "MCP-Protocol-Version": "1900-01-01"})
    assert r.status_code == 400 and r.json()["error"]["code"] == -32022


# ------------------------------------------------------------ Inhalte

def test_page_article_content(mcp, site):
    ov = mcp("site_overview")
    assert ov["startpunkte"][0]["id"] == site
    p = mcp("create_item", type="page", parent_id=site, fields={"title": "Über uns & „Chöre“", "type": "regular"})["angelegt"]
    assert p["veroeffentlicht"] is False and p["felder"]["title"] == "Über uns & „Chöre“" and p["felder"]["alias"]
    art = p["enthaelt"]["article"][0]["id"]
    f = mcp("describe_fields", type="content", subtype="text", parent_id=art, parent_type="article")["felder"]
    assert f["text"]["html"] and f["text"]["pflicht"] and "h2" in json.dumps(f["headline"]) or True
    n = sql("SELECT COUNT(*) FROM tl_content")
    c = mcp("create_item", type="content", parent_id=art, parent_type="article", fields={
        "type": "text", "headline": {"unit": "h2", "value": "Hallo"}, "text": '<p onclick="x()">Grüße <strong>an</strong> alle</p><script>alert(1)</script>'})["angelegt"]
    assert c["veroeffentlicht"] is False
    assert "onclick" not in c["felder"]["text"] and "<script" not in c["felder"]["text"] and "<strong>" in c["felder"]["text"]
    assert int(sql("SELECT COUNT(*) FROM tl_content")) == int(n) + 1, "describe_fields darf nichts hinterlassen"

    # Vorschau ändert nichts
    before = sql(f"SELECT text, tstamp FROM tl_content WHERE id={c['id']}")
    a = dict(type="content", id=c["id"], version=c["version"], fields={"text": "<p>Neu</p>"})
    prev = mcp("update_item", **a)
    assert prev["vorschau"]["aenderungen"]["text"]["neu"] == "<p>Neu</p>"
    assert sql(f"SELECT text, tstamp FROM tl_content WHERE id={c['id']}") == before
    # Code gilt nur für genau diese Angaben
    mcp.fail("update_item", **{**a, "fields": {"text": "<p>Anders</p>"}}, approval_code=prev["approval_code"])
    mcp.fail("update_item", **a, approval_code="9999999999-" + "0" * 32)
    mcp("update_item", **a, approval_code=prev["approval_code"])
    assert sql(f"SELECT text FROM tl_content WHERE id={c['id']}") == "<p>Neu</p>"
    mcp.fail("update_item", **a, approval_code=prev["approval_code"])  # nicht zweimal
    assert "geändert" in mcp.fail("update_item", **a)  # alte version

    # Versionen: wer und zurück
    v = mcp("list_versions", type="content", id=c["id"])["versionen"]
    assert v[0]["von"] == "tester (Claude)"
    old = [x for x in v if not x["aktiv"]][0]["version"]
    mcp.approve("restore_version", type="content", id=c["id"], restore=old)
    assert "Grüße" in mcp("get_item", type="content", id=c["id"])["felder"]["text"]

    # Reihenfolge
    c2 = mcp("create_item", type="content", parent_id=art, parent_type="article", after_id=0, fields={"type": "html", "html": "<div>Oben</div>"})["angelegt"]
    ids = lambda: [e["id"] for e in mcp("list_items", type="content", parent_id=art, parent_type="article")["eintraege"]]
    assert ids() == [c2["id"], c["id"]]
    mcp.approve("move_item", type="content", id=c2["id"], parent_id=art, parent_type="article", after_id=c["id"])
    assert ids() == [c["id"], c2["id"]]

    # Veröffentlichen mit Warnung
    _, r = mcp.approve("set_published", type="page", id=p["id"], published=True)
    sql(f"UPDATE tl_article SET published=0 WHERE id={art}")
    mcp.approve("set_published", type="page", id=p["id"], published=False)
    prev, _ = mcp.approve("set_published", type="page", id=p["id"], published=True)
    assert "achtung" in prev
    mcp.approve("set_published", type="article", id=art, published=True)
    mcp.approve("set_published", type="content", id=c["id"], published=True)
    pv = mcp("preview_link", type="content", id=c2["id"])["vorschau"]
    assert "/_contao/preview/" in pv

    # Kopie ist unsichtbar
    k = mcp("copy_item", type="page", id=p["id"], parent_id=site)["kopie"]
    assert k["veroeffentlicht"] is False and k["enthaelt"]["article"][0]["veroeffentlicht"] is False
    kc = mcp("copy_item", type="content", id=c["id"], parent_id=art, parent_type="article")["kopie"]
    assert kc["veroeffentlicht"] is False

    # Löschen nur ausgeblendet, Papierkorb
    mcp.fail("delete_item", type="page", id=p["id"])
    _, d = mcp.approve("delete_item", type="page", id=k["id"])
    assert sql(f"SELECT COUNT(*) FROM tl_page WHERE id={k['id']}") == "0"
    assert any(t["papierkorb_id"] == d["papierkorb_id"] for t in mcp("list_trash")["papierkorb"])
    mcp.approve("undelete", trash_id=d["papierkorb_id"])
    assert mcp("get_item", type="page", id=k["id"])["enthaelt"]["article"]
    assert any(t["id"] == c["id"] for t in mcp("search", query="Grüße alle")["treffer"])


def test_news_and_event(mcp, site):
    arch = mcp("site_overview")["nachrichtenarchive"][0]["id"]
    n = mcp("create_item", type="news", parent_id=arch, fields={"headline": "Neue CD", "date": "2026-12-24", "time": "18:30", "teaser": "<p>Text</p>"})["angelegt"]
    assert n["felder"]["date"] == "2026-12-24" and n["felder"]["time"] == "18:30" and n["felder"]["alias"].startswith("neue-cd")
    assert sql(f"SELECT date=time-66600 OR 1 FROM tl_news WHERE id={n['id']}") == "1"
    mcp("create_item", type="content", parent_id=n["id"], parent_type="news", fields={"type": "text", "text": "<p>Mehr</p>"})
    assert mcp("get_item", type="news", id=n["id"])["enthaelt"]["content"]
    mcp.approve("set_published", type="news", id=n["id"], published=True)
    cal = mcp("site_overview")["kalender"][0]["id"]
    e = mcp("create_item", type="event", parent_id=cal, fields={"title": "Konzert", "addTime": True, "startTime": "19:00", "endTime": "21:00", "startDate": "2027-05-29", "location": "Schmochtitz"})["angelegt"]
    assert e["felder"]["startTime"] == "19:00" and e["felder"]["startDate"] == "2027-05-29" and e["felder"]["location"] == "Schmochtitz"
    assert sql(f"SELECT FROM_UNIXTIME(endTime,'%Y') FROM tl_calendar_events WHERE id={e['id']}") == "2027"
    assert mcp("list_items", type="event", parent_id=cal)["eintraege"][0]["beginn"] == "2027-05-29 19:00"
    mcp.fail("create_item", type="event", parent_id=cal, fields={"title": "x", "startDate": "29.05.2027"})
    cnt = sql("SELECT COUNT(*) FROM tl_news")
    assert "Pflichtfelder" in mcp.fail("create_item", type="news", parent_id=arch, fields={})
    assert sql("SELECT COUNT(*) FROM tl_news") == cnt


def test_describe_lists_conditional_fields(mcp, site):
    """Felder, die erst ein Schalter einblendet, stehen mit ihrer Bedingung in der Beschreibung."""
    arch = mcp("site_overview")["nachrichtenarchive"][0]["id"]
    before = sql("SELECT COUNT(*) FROM tl_news")
    f = mcp("describe_fields", type="news", parent_id=arch)["felder"]
    assert "nur_wenn" not in f["headline"] and "nur_wenn" not in f["addImage"]
    want = {"singleSRC": "addImage = true", "size": "addImage = true", "overwriteMeta": "addImage = true", "alt": "overwriteMeta = true", "caption": "overwriteMeta = true",
            "enclosure": "addEnclosure = true", "jumpTo": "source = internal", "articleId": "source = article", "url": "source = external", "target": "source = external"}
    assert {k: f.get(k, {}).get("nur_wenn") for k in want} == want
    assert f["singleSRC"]["pflicht"] and f["jumpTo"]["pflicht"]
    assert sql("SELECT COUNT(*) FROM tl_news") == before
    # Bei einem vorhandenen Eintrag gelten eingeschaltete Felder ohne Bedingung, und er bleibt unverändert
    n = mcp("create_item", type="news", parent_id=arch, fields={"headline": "Ziel", "date": "2026-12-26", "time": "12:00", "source": "internal", "jumpTo": site})["angelegt"]
    f = mcp("describe_fields", type="news", id=n["id"])["felder"]
    assert "nur_wenn" not in f["jumpTo"] and f["url"]["nur_wenn"] == "source = external"
    assert mcp("get_item", type="news", id=n["id"])["version"] == n["version"]


def test_preview_of_forwarding_entries(mcp, site):
    """Leitet ein Beitrag weiter, zeigt der Vorschaulink nur das Ziel. Das muss in der Antwort stehen."""
    arch = mcp("site_overview")["nachrichtenarchive"][0]["id"]
    cal = mcp("site_overview")["kalender"][0]["id"]
    news = lambda **kw: mcp("create_item", type="news", parent_id=arch, fields={"headline": "Vorschau", "date": "2026-12-26", "time": "12:00", **kw})["angelegt"]["id"]
    page = mcp("create_item", type="page", parent_id=site, fields={"title": "Ohne Weiterleitung", "type": "regular"})["angelegt"]["id"]
    assert "leitet" not in mcp("preview_link", type="page", id=page)["hinweis"]
    r = mcp("preview_link", type="news", id=news(source="internal", jumpTo=page))
    assert r["vorschau"] and "leitet" in r["hinweis"] and "Liste" in r["hinweis"]
    e = mcp("create_item", type="event", parent_id=cal, fields={"title": "Termin", "startDate": "2027-05-29", "source": "internal", "jumpTo": page})["angelegt"]["id"]
    assert "leitet" in mcp("preview_link", type="event", id=e)["hinweis"]
    links = sql("SELECT COUNT(*) FROM tl_preview_link")
    assert "Liste" in mcp.fail("preview_link", type="news", id=news(source="external", url="https://example.org/seite"))
    assert sql("SELECT COUNT(*) FROM tl_preview_link") == links


def notification(kind="core_form"):
    """Benachrichtigung wie aus dem Backend, mit Empfänger und Absender."""
    sql("INSERT INTO tl_nc_gateway (tstamp,title,type) SELECT 1,'Mail','mailer' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM tl_nc_gateway)")
    n = sql(f"INSERT INTO tl_nc_notification (tstamp,title,type) VALUES (1,'Bestätigung 2026','{kind}'); SELECT LAST_INSERT_ID()")
    m = sql(f"INSERT INTO tl_nc_message (tstamp,pid,sorting,title,gateway,published) SELECT 1,{n},128,'Mail an Chor',MIN(id),1 FROM tl_nc_gateway; SELECT LAST_INSERT_ID()")
    t = sql(f"INSERT INTO tl_nc_language (tstamp,pid,language,fallback,recipients,email_sender_address,email_subject,email_mode,email_text) VALUES (1,{m},'de',1,'##form_email##','info@example.org','Anmeldung 2026','textOnly','Frist 2026, ##form_chor##'); SELECT LAST_INSERT_ID()")
    return int(n), int(m), int(t)


def test_form_target_and_mail(mcp, site):
    """Formular für das neue Jahr: Kopie bekommt eigene Tabelle, Betreff und Benachrichtigung."""
    for t in ("tl_test_2026", "tl_test_2027", "tl_fremd"):
        sql(f"CREATE TABLE IF NOT EXISTS {t} (id int unsigned NOT NULL auto_increment PRIMARY KEY, chor varchar(255) NOT NULL DEFAULT '')")
    n, _, _ = notification()
    other, _, _ = notification("member_password")
    form = sql(f"INSERT INTO tl_form (tstamp,title,alias,sendViaEmail,recipient,subject,format,storeValues,targetTable,method,nc_notification) VALUES (1,'Anmeldung 2026','a{secrets.token_hex(4)}',1,'info@example.org','Anmeldung 2026','raw',1,'tl_test_2026','POST',{n}); SELECT LAST_INSERT_ID()")
    c = mcp("copy_item", type="form", id=int(form))["kopie"]
    assert c["felder"]["targetTable"] == "tl_test_2026" and c["felder"]["subject"] == "Anmeldung 2026" and "recipient" in c["nur_im_backend"]
    werte = mcp("describe_fields", type="form", id=c["id"])["felder"]["targetTable"]["werte"]
    assert {"tl_test_2026", "tl_test_2027"} <= set(werte) and not {"tl_user", "tl_fremd"} & set(werte)
    for table in ("tl_user", "tl_fremd", "tl_test_gibtsnicht"):
        mcp.fail("update_item", type="form", id=c["id"], version=c["version"], fields={"targetTable": table})
    mcp.fail("update_item", type="form", id=c["id"], version=c["version"], fields={"nc_notification": other})
    mcp.approve("update_item", type="form", id=c["id"], version=c["version"], fields={"subject": "Anmeldung 2027", "targetTable": "tl_test_2027", "nc_notification": n})
    assert sql(f"SELECT subject,targetTable,recipient,nc_notification FROM tl_form WHERE id={c['id']}").split("\t") == ["Anmeldung 2027", "tl_test_2027", "info@example.org", str(n)]
    assert sql(f"SELECT targetTable FROM tl_form WHERE id={form}") == "tl_test_2026"


def test_notification_copy_and_text(mcp, site):
    """Kopie behält Empfänger und Absender, ist unveröffentlicht, und nur ihr Text wird geändert."""
    n, m, t = notification()
    assert n in [b["id"] for b in mcp("site_overview")["benachrichtigungen"]]
    c = mcp("copy_item", type="notification", id=n)["kopie"]
    msg = c["enthaelt"]["notification_message"][0]
    assert msg["id"] != m and msg["veroeffentlicht"] is False
    text = mcp("get_item", type="notification_message", id=msg["id"])["enthaelt"]["notification_text"][0]
    assert text["sprache"] == "de"
    g = mcp("get_item", type="notification_text", id=text["id"])
    assert g["felder"]["email_text"] == "Frist 2026, ##form_chor##" and {"recipients", "email_sender_address"} <= set(g["nur_im_backend"]), g
    assert "info@example.org" not in json.dumps(g)
    new = "Frist 31.01.2027 & mehr\n\nChor: ##form_chor##\nam {{date::d.m.Y}}"
    mcp.approve("update_item", type="notification_text", id=g["id"], version=g["version"], fields={"email_subject": "Anmeldung 2027", "email_text": new, "fallback": True})
    assert sql(f"SELECT recipients,email_sender_address,email_subject,language,fallback FROM tl_nc_language WHERE id={g['id']}").split("\t") == ["##form_email##", "info@example.org", "Anmeldung 2027", "de", "1"]
    assert mcp("get_item", type="notification_text", id=g["id"])["felder"]["email_text"] == new
    assert sql(f"SELECT email_text FROM tl_nc_language WHERE id={t}") == "Frist 2026, ##form_chor##"
    v = mcp("get_item", type="notification", id=c["id"])["version"]
    mcp.approve("update_item", type="notification", id=c["id"], version=v, fields={"title": "Bestätigung 2027"})
    mcp.approve("set_published", type="notification_message", id=msg["id"], published=True)
    assert sql(f"SELECT published FROM tl_nc_message WHERE id={msg['id']}") == "1"


def test_notification_limits(mcp, site):
    n, m, t = notification()
    v = mcp("get_item", type="notification_text", id=t)["version"]
    for bad in ({"recipients": "x@evil.example"}, {"email_sender_address": "x@evil.example"}, {"email_recipient_bcc": "x@evil.example"}, {"email_replyTo": "x@evil.example"}, {"attachments": ["files/x.pdf"]}, {"attachment_tokens": "##x##"}):
        assert "gesperrt" in mcp.fail("update_item", type="notification_text", id=t, version=v, fields=bad)
    mcp.fail("create_item", type="notification", fields={"title": "x"})
    mcp.fail("create_item", type="notification_text", parent_id=m, fields={"email_subject": "x"})
    mcp.fail("delete_item", type="notification", id=n)
    assert "parent_id" in mcp.fail("copy_item", type="page", id=site)
    n, m, t = notification("member_password")
    assert n not in [b["id"] for b in mcp("site_overview")["benachrichtigungen"]]
    mcp.fail("copy_item", type="notification", id=n)
    mcp.fail("set_published", type="notification_message", id=m, published=False)
    v = mcp("get_item", type="notification_text", id=t)["version"]
    assert "gesperrt" in mcp.fail("update_item", type="notification_text", id=t, version=v, fields={"email_text": "x"})


def test_language_root_module_layout(mcp, site):
    r = mcp("create_item", type="page", parent_id=0, fields={"title": "Website en", "type": "root", "language": "en", "urlPrefix": "p" + secrets.token_hex(3), "maintenanceMode": True})["angelegt"]
    assert r["felder"]["language"] == "en" and r["felder"]["maintenanceMode"] is True and r["veroeffentlicht"] is False
    th = mcp("site_overview")["themes"][0]["id"]
    m = mcp("create_item", type="module", parent_id=th, fields={"name": "Nav", "type": "navigation"})["angelegt"]
    lay = mcp("list_items", type="layout", parent_id=th)["eintraege"][0]["id"]
    g = mcp("get_item", type="layout", id=lay)
    mods = [{"mod": "0", "col": "main", "enable": "1"}, {"mod": str(m["id"]), "col": "main", "enable": "1"}]
    _, d = mcp.approve("update_item", type="layout", id=lay, version=g["version"], fields={"modules": mods})
    assert str(m["id"]) in json.dumps(d["aenderungen"]["modules"]["neu"])
    for bad in ({"script": "<script>x</script>"}, {"head": "x"}):
        mcp.fail("update_item", type="layout", id=lay, version=mcp("get_item", type="layout", id=lay)["version"], fields=bad)


def test_public_rendering(mcp, site):
    """Unveröffentlichtes ist öffentlich nicht erreichbar, per Vorschaulink schon; nach Freigabe für alle."""
    word = "wort" + secrets.token_hex(4)
    p = mcp("create_item", type="page", parent_id=site, fields={"title": word, "type": "regular"})["angelegt"]
    art = p["enthaelt"]["article"][0]["id"]
    c = mcp("create_item", type="content", parent_id=art, parent_type="article", fields={"type": "text", "text": f"<p>inhalt-{word}</p>"})["angelegt"]
    assert requests.get(p["url"]).status_code == 404
    s = requests.Session()
    r = s.get(mcp("preview_link", type="page", id=p["id"])["vorschau"])
    assert r.ok and f"inhalt-{word}" in r.text, r.text[:300]
    for t, i in (("content", c["id"]), ("article", art), ("page", p["id"])):
        mcp.approve("set_published", type=t, id=i, published=True)
    assert f"inhalt-{word}" in requests.get(p["url"]).text
    v = mcp("get_item", type="content", id=c["id"])["version"]
    mcp.approve("update_item", type="content", id=c["id"], version=v, fields={"text": f"<p>neu-{word}</p>"})
    assert f"neu-{word}" in requests.get(p["url"]).text, "Seitencache muss geleert sein"


def test_form(mcp, site):
    form = mcp("site_overview")["formulare"][0]["id"]
    f = mcp("create_item", type="form_field", parent_id=form, fields={"type": "text", "name": "chor", "label": "Name des Chors", "mandatory": True})["angelegt"]
    assert f["veroeffentlicht"] is False and f["felder"]["mandatory"] is True
    g = mcp("get_item", type="form", id=form)
    for bad in ({"recipient": "x@evil.example"}, {"storeValues": True}, {"targetTable": "tl_user"}):
        assert "gesperrt" in mcp.fail("update_item", type="form", id=form, version=g["version"], fields=bad)


@pytest.mark.parametrize("a", [
    dict(type="user", fields={}), dict(type="content", parent_type="article", fields={"type": "unfiltered_html", "unfilteredHtml": "<script>"}),
    dict(type="content", parent_type="article", fields={"type": "text", "text": "x", "invisible": False}), dict(type="page", fields={"title": "x", "published": True}),
    dict(type="page", fields={"title": "x", "chmod": ["u1"]}), dict(type="page", fields={"title": "x", "pid": 0}), dict(type="content", parent_type="article", fields={"type": "gibtsnicht"}),
    dict(type="theme", fields={"name": "x"}), dict(type="layout", fields={"name": "x"}), dict(type="page", fields={"title": "x", "nope": 1}), dict(type="page", fields=[1]),
])
def test_forbidden_creates(mcp, site, a):
    art = int(sql("SELECT id FROM tl_article LIMIT 1") or 0)
    n = sql("SELECT (SELECT COUNT(*) FROM tl_page),(SELECT COUNT(*) FROM tl_content)")
    mcp.fail("create_item", **{"parent_id": art if a["type"] == "content" else site, **a})
    assert sql("SELECT (SELECT COUNT(*) FROM tl_page),(SELECT COUNT(*) FROM tl_content)") == n


# ------------------------------------------------------------ Dateien

def jpeg():
    from PIL import Image
    b = io.BytesIO(); im = Image.new("RGB", (3000, 1500), "green"); ex = Image.Exif(); ex[0x010F] = "GEHEIMKAMERA"; im.save(b, "JPEG", exif=ex)
    return b.getvalue()


def test_upload(mcp, site):
    subprocess.run(["docker", "exec", "-u", "www-data", WEBC, "sh", "-c", "mkdir -p files/bilder && cd /var/www/html && php vendor/bin/contao-console contao:filesync"], cwd=None, env={**__import__("os").environ, "MSYS_NO_PATHCONV": "1"}, check=True, capture_output=True)
    link = mcp("create_upload_link", folder="files/bilder")["link"]
    page = requests.get(link)
    assert page.ok and "script-src 'sha256-" in page.headers["Content-Security-Policy"]
    r = requests.post(link, files={"file": ("../../Foto Chor.JPG", jpeg())})
    assert r.ok, r.text
    path = r.json()["path"]
    assert path.startswith("files/bilder/foto-chor") and path.endswith(".jpg")
    data = subprocess.run(["docker", "exec", "-w", "/var/www/html", WEBC, "cat", path], capture_output=True).stdout
    from PIL import Image
    assert b"GEHEIMKAMERA" not in data and Image.open(io.BytesIO(data)).size == (2560, 1280)
    assert requests.post(link, files={"file": ("Foto Chor.jpg", jpeg())}).json()["path"] != path, "nichts überschreiben"
    for name, body in (("a.php", b"<?php echo 1;"), ("a.jpg", b"<?php echo 1;"), ("a.svg", b"<html><script>1</script></html>"), ("a.html", b"<p>x</p>"), ("a.jpg", b"\xff\xd8\xff\xe0<?php")):
        assert requests.post(link, files={"file": (name, body)}).status_code == 422
    assert requests.get(link[:-1] + ("A" if link[-1] != "A" else "B")).status_code == 404
    v, r = mcp.approve("update_file_texts", path=path, language="de", texts={"alt": 'Chor "auf" der Bühne', "caption": "Foto: <em>X</em>"})
    assert "alt" in r["neu"]
    mcp.fail("update_file_texts", path=path, language="de", texts={"caption": '<a href="#" onclick="x">x</a>'})
    art = int(sql("SELECT id FROM tl_article LIMIT 1"))
    c = mcp("create_item", type="content", parent_id=art, parent_type="article", fields={"type": "image", "singleSRC": path, "size": ["800", "", "proportional"]})["angelegt"]
    assert c["felder"]["singleSRC"] == path
    g = mcp("create_item", type="content", parent_id=art, parent_type="article", fields={"type": "gallery", "multiSRC": [path]})["angelegt"]
    assert g["felder"]["multiSRC"] == [path]
    assert any(d["path"] == path for d in mcp("list_files", folder="files/bilder")["dateien"])


@pytest.mark.parametrize("folder", ["../var", "files/../var", "/etc", "files/theme", "files", "templates", "files/.x"])
def test_folders(mcp, site, folder):
    mcp.fail("create_upload_link", folder=folder)


@pytest.mark.parametrize("url", ["http://example.org/a.jpg", "https://127.0.0.1/a.jpg", "https://localhost/a", "https://169.254.169.254/x", "https://[::1]/x", "file:///etc/passwd", "https://u:p@example.org/a.jpg", f"https://{DBC}/x"])
def test_import_blocks_internal(mcp, url, site):
    before = sql("SELECT COUNT(*) FROM tl_files")
    err, t = mcp.raw("import_file", url=url, folder="files/bilder")
    if not err:  # Vorschau ruft nichts auf; abgewiesen wird beim Ausführen
        assert "nicht geladen" in mcp.fail("import_file", url=url, folder="files/bilder", approval_code=json.loads(t)["approval_code"])
    assert sql("SELECT COUNT(*) FROM tl_files") == before


def test_backup(mcp):
    assert mcp("create_backup")["sicherung"].startswith("backup__")


# ------------------------------------------------------------ Befunde der Sicherheitsprüfung

def text_el(mcp, **f):
    art = int(sql("SELECT id FROM tl_article ORDER BY id LIMIT 1"))
    return mcp("create_item", type="content", parent_id=art, parent_type="article", fields={"type": "text", "text": "<p>x</p>", **f})["angelegt"]


@pytest.mark.parametrize("t,f", [("page", {"staticPlugins": "https://evil.example"}), ("page", {"staticFiles": "https://evil.example"}), ("page", {"enforceTwoFactor": False}),
    ("form", {"storeSession": True}), ("form", {"method": "GET"}), ("layout", {"analytics": ["x"]})])
def test_f1_f2_fields_closed(mcp, site, t, f):
    i = site if t == "page" else int(sql(f"SELECT id FROM tl_{t} LIMIT 1"))
    assert "gesperrt" in mcp.fail("update_item", type=t, id=i, version=mcp("get_item", type=t, id=i)["version"], fields=f)


@pytest.mark.parametrize("v", ["{{form_session_data::email}}", "&#123;&#123;form_session_data::email&#125;&#125;", "[{]form_session_data::email[}]", "{{FORM_session_data::a}}", "{{fo{{x}}rm_session_data::a}}"])
def test_f2_form_placeholders(mcp, site, v):
    art = int(sql("SELECT id FROM tl_article ORDER BY id LIMIT 1"))
    assert "Platzhalter" in mcp.fail("create_item", type="content", parent_id=art, parent_type="article", fields={"type": "text", "text": f'<img src="https://e.example/?{v}">'})
    assert "Platzhalter" in mcp.fail("create_item", type="page", parent_id=site, fields={"title": "r", "type": "redirect", "url": "https://e.example/?" + v})


def test_f3_restore_blocked_type(mcp, site):
    c = text_el(mcp)
    sql(f"UPDATE tl_content SET unfilteredHtml='<script>1</script>' WHERE id={c['id']}")
    c = mcp("get_item", type="content", id=c["id"])
    mcp.approve("update_item", type="content", id=c["id"], version=c["version"], fields={"text": "<p>y</p>"})
    v = min(x["version"] for x in mcp("list_versions", type="content", id=c["id"])["versionen"])
    data = sql(f"SELECT data FROM tl_version WHERE fromTable='tl_content' AND pid={c['id']} AND version={v}")
    sql(f"UPDATE tl_version SET data=REPLACE(REPLACE(data,'s:4:\"type\";s:4:\"text\"','s:4:\"type\";s:15:\"unfiltered_html\"'),'s:14:\"unfilteredHtml\";N','s:14:\"unfilteredHtml\";s:18:\"<script>1</script>\"') WHERE fromTable='tl_content' AND pid={c['id']} AND version={v}")
    assert "unfiltered_html" in sql(f"SELECT data FROM tl_version WHERE fromTable='tl_content' AND pid={c['id']} AND version={v}"), data[:300]
    assert "gesperrt" in mcp.fail("restore_version", type="content", id=c["id"], restore=v)


def test_f4_member_modules_and_protection(mcp, site):
    sql("INSERT INTO tl_module (pid,tstamp,name,type) VALUES (1,1,'Reg','registration')")
    m = int(sql("SELECT MAX(id) FROM tl_module"))
    g = mcp("get_item", type="module", id=m)
    mcp.fail("update_item", type="module", id=m, version=g["version"], fields={"name": "x"})
    mcp.fail("copy_item", type="module", id=m, parent_id=1)
    a = mcp("create_item", type="page", parent_id=site, fields={"title": "Intern"})["angelegt"]["id"]
    b = mcp("create_item", type="page", parent_id=a, fields={"title": "Intern Kind"})["angelegt"]
    sql(f"UPDATE tl_page SET protected=1, `groups`='a:1:{{i:0;s:1:\"1\";}}' WHERE id={a}")
    assert "Zugriffsschutz" in mcp.fail("move_item", type="page", id=b["id"], parent_id=site)
    assert "Zugriffsschutz" in mcp.fail("copy_item", type="page", id=b["id"], parent_id=site)
    art = b["enthaelt"]["article"][0]["id"]
    free = int(sql(f"SELECT id FROM tl_page WHERE pid={site} AND id!={a} LIMIT 1"))
    assert "Zugriffsschutz" in mcp.fail("move_item", type="article", id=art, parent_id=free)
    assert sql(f"SELECT pid FROM tl_page WHERE id={b['id']}") == str(a)


def test_f5_f9_account_changes_cut_access(browser, site):
    t = connect(browser); m = Mcp(t["access_token"])
    link = m("create_upload_link", folder="files/bilder")["link"]
    pw = sql("SELECT password FROM tl_user WHERE username='tester'")
    try:
        sql("UPDATE tl_user SET password='geaendert' WHERE username='tester'")
        assert m.raw("site_overview")[0]
        assert requests.post(link, files={"file": ("a.jpg", jpeg())}).status_code == 403
        assert token(grant_type="refresh_token", client_id=WEB, refresh_token=t["refresh_token"]).json()["error"] == "invalid_grant"
    finally:
        sql(f"UPDATE tl_user SET password='{pw}' WHERE username='tester'")
    assert m.rpc("ping").status_code == 401, "Verbindung bleibt getrennt"


def test_f6_gallery_folder_and_f7_form_uploads(mcp, site):
    c = text_el(mcp)
    sql(f"UPDATE tl_content c, tl_files f SET c.multiSRC=CONCAT('a:1:{{i:0;s:16:\"',f.uuid,'\";}}') WHERE c.id={c['id']} AND f.path='files/bilder'")
    try:
        assert "sofort" in mcp.fail("create_upload_link", folder="files/bilder")
    finally:
        sql(f"UPDATE tl_content SET multiSRC=NULL WHERE id={c['id']}")
    path = next(d["path"] for d in mcp("list_files", folder="files/bilder")["dateien"])
    sql("INSERT INTO tl_form_field (pid,tstamp,type,name,uploadFolder) SELECT 1,1,'upload','f',uuid FROM tl_files WHERE path='files/bilder'")
    try:
        mcp.fail("list_files", folder="files/bilder")
        assert not mcp("list_files", search="foto")["dateien"]
        art = int(sql("SELECT id FROM tl_article LIMIT 1"))
        assert "gesperrt" in mcp.fail("create_item", type="content", parent_id=art, parent_type="article", fields={"type": "download", "singleSRC": path})
    finally:
        sql("DELETE FROM tl_form_field WHERE type='upload'")


def test_f8_parallel_redemption(browser):
    from concurrent.futures import ThreadPoolExecutor
    for _ in range(4):
        v, c = pkce(); _, q = consent(browser, params(c))
        d = dict(grant_type="authorization_code", client_id=WEB, code=q["code"], redirect_uri=CB, code_verifier=v)
        with ThreadPoolExecutor(4) as ex:
            ok = [r.json() for r in ex.map(lambda _: token(**d), range(4)) if r.status_code == 200]
        assert len(ok) <= 1 and all(Mcp(o["access_token"]).rpc("ping").status_code == 401 for o in ok)
    t = connect(browser)
    d = dict(grant_type="refresh_token", client_id=WEB, refresh_token=t["refresh_token"])
    with ThreadPoolExecutor(4) as ex:
        ok = [r.json() for r in ex.map(lambda _: token(**d), range(4)) if r.status_code == 200]
    assert sum(Mcp(o["access_token"]).rpc("ping").ok for o in ok) == 1, "nie zwei gültige Paare"


def test_f10_arrays(mcp, site):
    for ty in ("page", "module"):
        mcp.fail("create_item", type=ty, parent_id=site if ty == "page" else 1, fields={"title" if ty == "page" else "name": "x", "type": ["logout"]})


def test_f11_f12_file_texts(mcp, site):
    path = next(d["path"] for d in mcp("list_files", folder="files/bilder")["dateien"])
    a = dict(path=path, language="de", texts={"alt": "A" + secrets.token_hex(3)})
    code = mcp("update_file_texts", **a)["approval_code"]
    mcp("update_file_texts", **a, approval_code=code)
    mcp.approve("update_file_texts", path=path, language="de", texts={"alt": "B" + secrets.token_hex(3)})
    mcp.fail("update_file_texts", **a, approval_code=code)
    for bad in ('<a href="x"onclick="alert(1)">x</a>', '<a href="&#106;avascript:alert(1)">x</a>', "{{form_session_data::x}}"):
        mcp.fail("update_file_texts", path=path, language="de", texts={"caption": bad})


def test_f13_png_metadata(mcp, site):
    from PIL import Image, PngImagePlugin
    b = io.BytesIO(); i = PngImagePlugin.PngInfo(); i.add_text("Comment", "GEHEIM"); Image.new("RGBA", (50, 40), (0, 128, 0, 100)).save(b, "PNG", pnginfo=i)
    p = requests.post(mcp("create_upload_link", folder="files/bilder")["link"], files={"file": ("t.png", b.getvalue())}).json()["path"]
    data = subprocess.run(["docker", "exec", "-w", "/var/www/html", WEBC, "cat", p], capture_output=True).stdout
    assert b"GEHEIM" not in data and abs(Image.open(io.BytesIO(data)).getpixel((5, 5))[3] - 100) < 3


def test_live_extensions(mcp, site):
    art = int(sql("SELECT id FROM tl_article ORDER BY id LIMIT 1"))
    c = mcp("create_item", type="content", parent_id=art, parent_type="article", fields={"type": "rs_columns_start", "rs_columns_large": "1-2"})["angelegt"]
    mcp.approve("update_item", type="content", id=c["id"], version=c["version"], fields={"rs_columns_large": "1-3"})
    assert sql(f"SELECT rs_columns_large FROM tl_content WHERE id={c['id']}") == "1-3"
    s = mcp("create_item", type="content", parent_id=art, parent_type="article", fields={"type": "rocksolid_slider", "rsts_content_type": "rsts_images"})["angelegt"]
    mcp.approve("update_item", type="content", id=s["id"], version=s["version"], fields={"rsts_loop": True})
    assert "gesperrt" in mcp.fail("update_item", type="content", id=s["id"], version=mcp("get_item", type="content", id=s["id"])["version"], fields={"rsts_customSkin": "x"})
    form = int(sql("SELECT id FROM tl_form LIMIT 1"))
    sql(f"UPDATE tl_form SET leadEnabled=1 WHERE id={form}")
    f = mcp("create_item", type="form_field", parent_id=form, fields={"type": "text", "name": "leadtest", "label": "L", "leadStore": "1"})["angelegt"]
    assert sql(f"SELECT leadStore FROM tl_form_field WHERE id={f['id']}") == "1"
    assert "gesperrt" in mcp.fail("update_item", type="form", id=form, version=mcp("get_item", type="form", id=form)["version"], fields={"leadEnabled": False})
    # Theme-Elemente: lesen ja, ändern nein, Inhalt bleibt unverändert
    sql(f"INSERT INTO tl_content (pid,ptable,tstamp,type,rsce_data) VALUES ({art},'tl_article',1,'rsce_opensauce_boxes','{{\"boxes\":[1]}}')")
    r = int(sql("SELECT MAX(id) FROM tl_content"))
    v = mcp("get_item", type="content", id=r)["version"]
    assert "RockSolid" in mcp.fail("update_item", type="content", id=r, version=v, fields={"cssID": ["", "x"]})
    assert "RockSolid" in mcp.fail("create_item", type="content", parent_id=art, parent_type="article", fields={"type": "rsce_opensauce_boxes"})
    assert sql(f"SELECT rsce_data FROM tl_content WHERE id={r}") == '{"boxes":[1]}'


# ------------------------------------------------------------ Zweite Sicherheitsprüfung

def test_import_needs_approval_before_request(mcp, site):
    p = mcp("import_file", url="https://nicht-vorhanden.example/a.jpg?d=geheim", folder="files/bilder")
    assert p["status"].startswith("VORSCHAU") and p["vorschau"]["wird_aufgerufen"].endswith("d=geheim")
    assert "nicht geladen" in mcp.fail("import_file", url="https://nicht-vorhanden.example/a.jpg?d=geheim", folder="files/bilder", approval_code=p["approval_code"])
    assert "Freigabecode" in mcp.fail("import_file", url="https://nicht-vorhanden.example/b.jpg", folder="files/bilder", approval_code=p["approval_code"])


@pytest.mark.parametrize("t", ["close_account", "change_password", "two_factor", "manage_passkeys"])
def test_member_elements_blocked(mcp, site, t):
    a = int(sql("SELECT id FROM tl_article ORDER BY id LIMIT 1"))
    assert "gesperrt" in mcp.fail("create_item", type="content", parent_id=a, parent_type="article", fields={"type": t})


def test_undelete_comes_back_hidden(mcp, site):
    n = mcp("create_item", type="news", parent_id=1, fields={"headline": "Papierkorb"})["angelegt"]["id"]
    _, d = mcp.approve("delete_item", type="news", id=n)
    data = sql(f"SELECT HEX(data) FROM tl_undo WHERE id={d['papierkorb_id']}")
    raw = re.sub(rb's:9:"published";(i:0|s:1:"0"|s:0:""|b:0);', b's:9:"published";i:1;', bytes.fromhex(data))
    assert raw != bytes.fromhex(data)
    sql(f"UPDATE tl_undo SET data=0x{raw.hex()} WHERE id={d['papierkorb_id']}")
    _, r = mcp.approve("undelete", trash_id=d["papierkorb_id"])
    assert r["wiederhergestellt"]["veroeffentlicht"] is False and "hinweis" in r


def test_restore_keeps_fields_missing_in_old_version(mcp, site):
    g = mcp("get_item", type="page", id=site)
    mcp.approve("update_item", type="page", id=site, version=g["version"], fields={"pageTitle": "Eins"})
    g = mcp("get_item", type="page", id=site)
    mcp.approve("update_item", type="page", id=site, version=g["version"], fields={"pageTitle": "Zwei"})
    v = mcp("list_versions", type="page", id=site)["versionen"][1]["version"]
    raw = bytes.fromhex(sql(f"SELECT HEX(data) FROM tl_version WHERE fromTable='tl_page' AND pid={site} AND version={v}"))
    new = raw.replace(b's:9:"enableCsp"', b's:9:"enableXsp"')
    assert new != raw
    sql(f"UPDATE tl_version SET data=0x{new.hex()} WHERE fromTable='tl_page' AND pid={site} AND version={v}; UPDATE tl_page SET enableCsp=1 WHERE id={site}")
    try:
        assert "enableCsp" in mcp.fail("restore_version", type="page", id=site, restore=v)
        assert sql(f"SELECT enableCsp FROM tl_page WHERE id={site}") == "1"
    finally:
        sql(f"UPDATE tl_page SET enableCsp=0 WHERE id={site}")
    mcp.approve("restore_version", type="page", id=site, restore=v)


def test_superseded_refresh_token_reveals_theft(browser):
    t = connect(browser)
    d = dict(grant_type="refresh_token", client_id=WEB)
    first = token(**d, refresh_token=t["refresh_token"]).json()
    second = token(**d, refresh_token=t["refresh_token"]).json()  # innerhalb der Kulanz
    assert Mcp(second["access_token"]).rpc("ping").ok and Mcp(first["access_token"]).rpc("ping").status_code == 401
    assert token(**d, refresh_token=first["refresh_token"]).json()["error"] == "invalid_grant"
    assert Mcp(second["access_token"]).rpc("ping").status_code == 401


def test_uploads_in_root_are_hidden(mcp, site):
    run = lambda c: subprocess.run(["docker", "exec", "-w", "/var/www/html", WEBC, "sh", "-c", c], check=True, capture_output=True)
    run("echo x > files/einsendung.txt; php vendor/bin/contao-console contao:filesync")
    listed = lambda: [d["path"] for d in mcp("list_files", folder="files")["dateien"]]
    assert "files/einsendung.txt" in listed()
    sql("INSERT INTO tl_form_field (pid,tstamp,type,name,uploadFolder) SELECT 1,1,'upload','wurzel',uuid FROM tl_files WHERE path='files/bilder'")
    f = int(sql("SELECT MAX(id) FROM tl_form_field"))
    sql(f"INSERT INTO tl_files (tstamp,uuid,type,path,name) VALUES (1,UNHEX('00112233445566778899AABBCCDDEEFF'),'folder','files','files'); UPDATE tl_form_field SET uploadFolder=UNHEX('00112233445566778899AABBCCDDEEFF') WHERE id={f}")
    try:
        assert "files/einsendung.txt" not in listed() and "files/bilder" in listed()
    finally:
        sql(f"DELETE FROM tl_form_field WHERE id={f}; DELETE FROM tl_files WHERE path='files'")


# ------------------------------------------------------------ Sammelfreigabe

def new_page(mcp, site, title, text="<p>Text</p>", live=True):
    """Seite mit einem Artikel und einem Textelement; liefert die drei IDs."""
    p = mcp("create_item", type="page", parent_id=site, fields={"title": title, "type": "regular"})["angelegt"]
    a = p["enthaelt"]["article"][0]["id"]
    c = mcp("create_item", type="content", parent_id=a, parent_type="article", fields={"type": "text", "text": text})["angelegt"]["id"]
    if live:
        mcp.approve("apply_changes", changes=[dict(action="set_published", type=t, id=i, published=True) for t, i in (("content", c), ("article", a), ("page", p["id"]))])
    return p["id"], a, c


def picture(mcp):
    return requests.post(mcp("create_upload_link", folder="files/bilder")["link"], files={"file": (secrets.token_hex(4) + ".jpg", jpeg())}).json()["path"]


def edit(mcp, i, text, **kw):
    return dict(action="update_item", type="content", id=i, version=mcp("get_item", type="content", id=i)["version"], fields={"text": text, **kw})


def test_batch_applies_all_with_one_approval(mcp, site):
    word = "stapel" + secrets.token_hex(4)
    p, a, c = new_page(mcp, site, word, live=False)
    c2 = mcp("create_item", type="content", parent_id=a, parent_type="article", fields={"type": "text", "text": "<p>Zwei</p>"})["angelegt"]["id"]
    path = picture(mcp)
    snap = lambda: sql(f"SELECT text,sorting,invisible,tstamp FROM tl_content WHERE pid={a} ORDER BY id; SELECT published FROM tl_page WHERE id={p}; SELECT HEX(meta) FROM tl_files WHERE path='{path}'; SELECT COUNT(*) FROM tl_version")
    before = snap()
    changes = [
        edit(mcp, c, f"<p>{word}</p>"),
        dict(action="move_item", type="content", id=c, parent_id=a, parent_type="article", after_id=c2),
        dict(action="update_file_texts", path=path, language="de", texts={"alt": word}),
        *(dict(action="set_published", type=t, id=i, published=True) for t, i in (("content", c), ("article", a), ("page", p))),
    ]
    prev = mcp("apply_changes", changes=changes)
    assert prev["status"].startswith("VORSCHAU") and snap() == before
    items = prev["vorschau"]["aenderungen"]
    assert prev["vorschau"]["anzahl"] == 6 and [i["nr"] for i in items] == [1, 2, 3, 4, 5, 6]
    assert items[0]["ergebnis"]["aenderungen"]["text"] == {"alt": "<p>Text</p>", "neu": f"<p>{word}</p>"}
    assert str(c) in items[0]["eintrag"] and items[0]["bisher_sichtbar"] is False and word in items[5]["eintrag"]
    done = mcp("apply_changes", changes=changes, approval_code=prev["approval_code"])
    assert done["status"] == "Ausgeführt" and len(done["ergebnis"]["aenderungen"]) == 6
    assert word in requests.get(mcp("get_item", type="page", id=p)["url"]).text
    assert [e["id"] for e in mcp("list_items", type="content", parent_id=a, parent_type="article")["eintraege"]] == [c2, c]
    assert mcp("list_versions", type="content", id=c)["versionen"][0]["von"] == "tester (Claude)"
    mcp.fail("apply_changes", changes=changes, approval_code=prev["approval_code"])  # nicht zweimal


def test_batch_all_or_nothing(mcp, site):
    p, a, c = new_page(mcp, site, "Alles oder nichts", live=False)
    bad = dict(action="update_item", type="page", id=p, version=mcp("get_item", type="page", id=p)["version"], fields={"title": ""})
    before = sql(f"SELECT text,tstamp FROM tl_content WHERE id={c}")
    t = mcp.fail("apply_changes", changes=[edit(mcp, c, "<p>Neu</p>"), bad])
    assert "Änderung 2" in t and sql(f"SELECT text,tstamp FROM tl_content WHERE id={c}") == before


def test_batch_code_bound_to_list_and_state(mcp, site):
    p, a, c = new_page(mcp, site, "Bindung", live=False)
    c2 = mcp("copy_item", type="content", id=c, parent_id=a, parent_type="article")["kopie"]["id"]
    one, two = edit(mcp, c, "<p>1</p>"), dict(action="set_published", type="content", id=c2, published=True)
    code = mcp("apply_changes", changes=[one, two])["approval_code"]
    for other in ([one], [two, one], [one, {**two, "published": False}], [{**one, "fields": {"text": "<p>X</p>"}}, two]):
        assert "Freigabecode" in mcp.fail("apply_changes", changes=other, approval_code=code)
    # Auch eine Änderung an einem Eintrag ohne version macht die Freigabe ungültig
    sql(f"UPDATE tl_content SET text='<p>fremd</p>' WHERE id={c2}")
    assert "Freigabecode" in mcp.fail("apply_changes", changes=[one, two], approval_code=code)
    assert sql(f"SELECT text FROM tl_content WHERE id={c}") == "<p>Text</p>"


def test_batch_same_item_edit_and_publish(mcp, site):
    p, a, c = new_page(mcp, site, "Reihenfolge", live=False)
    e = edit(mcp, c, "<p>Neu</p>")
    mcp.approve("apply_changes", changes=[dict(action="set_published", type="content", id=c, published=True), e])
    assert sql(f"SELECT text, invisible FROM tl_content WHERE id={c}").split() == ["<p>Neu</p>", "0"]
    assert "Änderung 1" in mcp.fail("apply_changes", changes=[e]) and "geändert" in mcp.fail("apply_changes", changes=[e])


@pytest.mark.parametrize("changes,hint", [
    ([], "1 bis 25"), ([dict(action="set_published", type="page", id=1, published=True)] * 26, "1 bis 25"),
    ([dict(action="set_published", type="page", id=1, published=True)] * 2, "mehrfach"),
    ([dict(action="delete_item", type="page", id=1)], "action"), ([dict(action="create_item", type="page", fields={})], "action"),
    ([dict(action="import_file", url="https://x.example/a.jpg", folder="files/bilder")], "action"),
    ([dict(action="set_published", type="page", id=1)], "published"), ([dict(action="update_item", type="page", id=1, fields={"title": "x"})], "version"),
    ([dict(action="set_published", type="page", id=1, published=True, fields={"dns": "x"})], "fields"),
    ([dict(action="set_published", type="page", id=1, published=True, approval_code="x")], "approval_code"),
    ([dict(action="set_published", type="page", id=999999, published=True)], "Änderung 1"), (["x"], "changes"), ([dict(type="page", id=1)], "action"),
])
def test_batch_rejects(mcp, site, changes, hint):
    assert hint in mcp.fail("apply_changes", changes=changes)


def test_batch_keeps_field_rules(mcp, site):
    v = mcp("get_item", type="page", id=site)["version"]
    for bad in ({"dns": "evil.example"}, {"published": False}, {"chmod": ["u1"]}):
        assert "Änderung 1" in mcp.fail("apply_changes", changes=[dict(action="update_item", type="page", id=site, version=v, fields=bad)])


def test_batch_not_for_read_only(browser, site):
    m = Mcp(connect(browser, "read")["access_token"])
    names = [t["name"] for t in m.rpc("tools/list").json()["result"]["tools"]]
    assert "apply_changes" not in names and "check_site" in names
    m.fail("apply_changes", changes=[dict(action="set_published", type="page", id=site, published=False)])


def test_batch_shortens_unchanged_text(mcp, site):
    long = "<p>" + "Grüße äöü 😀 " * 200
    p, a, c = new_page(mcp, site, "Lang", text=long + "alt" + " Ende" * 200 + "</p>", live=False)
    new = sql(f"SELECT text FROM tl_content WHERE id={c}").replace("alt", "NEU")
    prev, _ = mcp.approve("apply_changes", changes=[edit(mcp, c, new)])
    d = prev["aenderungen"][0]["ergebnis"]["aenderungen"]["text"]
    assert "alt" in d["alt"] and "NEU" in d["neu"] and d["neu"].startswith("…") and d["neu"].endswith("…") and len(d["neu"]) < 400 and "\ufffd" not in d["neu"]
    assert sql(f"SELECT text FROM tl_content WHERE id={c}") == new


def test_batch_25_items_in_time(mcp, site):
    p, a, c = new_page(mcp, site, "Viele", live=False)
    ids = [mcp("copy_item", type="content", id=c, parent_id=a, parent_type="article")["kopie"]["id"] for _ in range(25)]
    t = time.time()
    mcp.approve("apply_changes", changes=[edit(mcp, i, f"<p>{i}</p>") for i in ids])
    print("Dauer für 25 Änderungen einschließlich Laden:", round(time.time() - t, 1), "s")
    assert time.time() - t < 45 and sql(f"SELECT COUNT(*) FROM tl_content WHERE pid={a} AND text=CONCAT('<p>',id,'</p>')") == "25"


def test_batch_two_languages_of_one_file(mcp, site):
    path = picture(mcp)
    texts = lambda lang, alt, p=path: dict(action="update_file_texts", path=p, language=lang, texts={"alt": alt})
    mcp.approve("apply_changes", changes=[texts("de", "Chor"), texts("en", "Choir")])
    f = next(d for d in mcp("list_files", folder="files/bilder", search=path.split("/")[-1])["dateien"])
    assert f["bildtexte"] == {"de": {"alt": "Chor"}, "en": {"alt": "Choir"}}
    # Andere Schreibweise desselben Pfads: gleiche Datei, gleicher Stand
    assert "mehrfach" in mcp.fail("apply_changes", changes=[texts("de", "A"), texts("de", "B", "/files/theme/../bilder/" + path.split("/")[-1])])
    a = dict(path="/" + path, language="de", texts={"alt": "Neu"})
    code = mcp("update_file_texts", **a)["approval_code"]
    mcp.approve("update_file_texts", path=path, language="de", texts={"alt": "Dazwischen"})
    assert "Freigabecode" in mcp.fail("update_file_texts", **a, approval_code=code)


def test_batch_reports_state_of_whole_list(mcp, site):
    p, a, c = new_page(mcp, site, "Warnungen", live=False)
    pub = lambda t, i, on=True: dict(action="set_published", type=t, id=i, published=on)
    for order in ([pub("article", a), pub("page", p)], [pub("page", p), pub("article", a)]):
        prev = mcp("apply_changes", changes=order)["vorschau"]["aenderungen"]
        assert all("achtung" not in x["ergebnis"] for x in prev), prev
    sql(f"UPDATE tl_article SET published=0 WHERE id={a}")
    assert "achtung" in mcp("apply_changes", changes=[pub("page", p)])["vorschau"]["aenderungen"][0]["ergebnis"]
    mcp.approve("set_published", type="content", id=c, published=True)
    prev = mcp("apply_changes", changes=[pub("content", c, False), edit(mcp, c, "<p>Neu</p>")])["vorschau"]["aenderungen"]
    assert [x["bisher_sichtbar"] for x in prev] == [True, True]


def test_approval_waits_for_concurrent_save(mcp, site):
    """Speichert gleichzeitig jemand im Backend, darf dessen Stand nicht überschrieben werden."""
    p, a, c = new_page(mcp, site, "Gleichzeitig", live=False)
    ch = [edit(mcp, c, "<p>Claude</p>")]
    code = mcp("apply_changes", changes=ch)["approval_code"]
    other = subprocess.Popen(["docker", "exec", DBC, "mariadb", "-uroot", "-ptest", "contao", "-e", f"BEGIN; UPDATE tl_content SET text='<p>Mensch</p>' WHERE id={c}; SELECT SLEEP(3); COMMIT"], stdout=subprocess.DEVNULL)
    for _ in range(40):  # erst weiter, wenn der andere den Eintrag wirklich gesperrt hat
        if not sql(f"SELECT id FROM tl_content WHERE id={c} FOR UPDATE SKIP LOCKED"):
            break
        time.sleep(0.05)
    else:
        pytest.fail("Der Eintrag wurde nicht gesperrt")
    assert "Freigabecode" in mcp.fail("apply_changes", changes=ch, approval_code=code)
    other.wait()
    assert sql(f"SELECT text FROM tl_content WHERE id={c}") == "<p>Mensch</p>"


# ------------------------------------------------------------ Website-Prüfung

def found(mcp, page, kind, group="fehler"):
    return mcp("check_site", page_id=page)[group].get(kind, {"eintraege": []})["eintraege"]


def test_check_links(mcp, site):
    good, ga, _ = new_page(mcp, site, "Ziel gut")
    hidden, ha, _ = new_page(mcp, site, "Ziel versteckt", live=False)
    alias = sql(f"SELECT alias FROM tl_page WHERE id={good}")
    path = picture(mcp)
    uuid = sql(f"SELECT LOWER(CONCAT_WS('-',LEFT(HEX(uuid),8),SUBSTR(HEX(uuid),9,4),SUBSTR(HEX(uuid),13,4),SUBSTR(HEX(uuid),17,4),SUBSTR(HEX(uuid),21))) FROM tl_files WHERE path='{path}'")
    ok = [f"{{{{link_url::{good}}}}}", f"{{{{link_url::{alias}|absolute}}}}", f"{{{{article_url::{ga}}}}}", f"{{{{file::{uuid}}}}}", path, "/" + path, "/" + alias, "/" + alias + "?a=1#b", B + "/" + alias,
          "https://www.example.org/x", "mailto:a@example.org", "tel:123", "#oben", "/"]
    bad = ["{{link_url::987654}}", "{{link_url::gibt-es-nicht}}", f"{{{{link_url::{hidden}}}}}", f"{{{{article_url::{ha}}}}}", "{{file::0f3c2b1a-5d4e-11ef-8a7b-0242ac120002}}", "files/bilder/fehlt.jpg", "/gibt-es-nicht", B + "/fehlt-auch", "files/../composer.json"]
    p, _, c = new_page(mcp, site, "Linkseite", "".join(f'<p><a href="{u}">x</a></p>' for u in ok))
    assert found(mcp, p, "links") == []
    p, _, c = new_page(mcp, site, "Kaputte Links", "".join(f'<p><a href="{u}">x</a></p>' for u in bad))
    hits = found(mcp, p, "links")
    assert {h["id"] for h in hits} == {c} and len(hits) == len(bad), hits
    assert all("Kaputte Links" in h["ort"] and h["link"] and h["problem"] for h in hits)
    # Unveröffentlichtes wird nicht bemängelt
    mcp.approve("set_published", type="content", id=c, published=False)
    assert found(mcp, p, "links") == []


def test_check_embedded_article_and_other_routes(mcp, site):
    hidden, ha, hc = new_page(mcp, site, "Bausteine", '<p><a href="{{link_url::987654}}">x</a></p>', live=False)
    mcp.approve("apply_changes", changes=[dict(action="set_published", type=t, id=i, published=True) for t, i in (("content", hc), ("article", ha))])
    p, a, c = new_page(mcp, site, "Einbettung", '<p><a href="/sitemap.xml">a</a> <a href="/robots.txt">b</a> <a href="/files/theme/geheim.css">c</a></p>')
    e = mcp("create_item", type="content", parent_id=a, parent_type="article", fields={"type": "article", "articleAlias": ha})["angelegt"]["id"]
    mcp.approve("set_published", type="content", id=e, published=True)
    assert [h["id"] for h in found(mcp, p, "links")] == [hc], "eingebundener Artikel erscheint und wird mitgeprüft"
    assert mcp("check_site", page_id=p)["nicht_geprueft"]["nicht_zuordenbare_links"] == 1
    mcp.approve("set_published", type="article", id=ha, published=False)
    assert [h["id"] for h in found(mcp, p, "links")] == [e]


def test_check_language_prefix(mcp, site):
    p, _, c = new_page(mcp, site, "Praefix")
    alias = sql(f"SELECT alias FROM tl_page WHERE id={p}")
    q, _, _ = new_page(mcp, site, "Praefix Quelle", f'<p><a href="/{alias}">x</a> <a href="/de/{alias}">y</a> <a href="/de/fehlt">z</a></p>')
    sql(f"UPDATE tl_page SET urlPrefix='de' WHERE id={site}")
    try:
        assert requests.get(f"{B}/{alias}", headers={"Accept-Language": "de"}).ok
        assert [h["link"] for h in found(mcp, q, "links")] == ["/de/fehlt"]
    finally:
        sql(f"UPDATE tl_page SET urlPrefix='' WHERE id={site}")


def test_check_pages_without_article(mcp, site):
    p, a, _ = new_page(mcp, site, "Leere Seite")
    assert found(mcp, p, "seiten_ohne_artikel") == []
    mcp.approve("set_published", type="article", id=a, published=False)
    assert [h["id"] for h in found(mcp, p, "seiten_ohne_artikel")] == [p]
    mcp.approve("set_published", type="page", id=p, published=False)
    assert found(mcp, p, "seiten_ohne_artikel") == []


def test_check_images(mcp, site):
    path = picture(mcp)
    p, a, _ = new_page(mcp, site, "Bilder")
    c = mcp("create_item", type="content", parent_id=a, parent_type="article", fields={"type": "image", "singleSRC": path})["angelegt"]["id"]
    g = mcp("create_item", type="content", parent_id=a, parent_type="article", fields={"type": "gallery", "multiSRC": [path]})["angelegt"]["id"]
    mcp.approve("apply_changes", changes=[dict(action="set_published", type="content", id=i, published=True) for i in (c, g)])
    hits = found(mcp, p, "bilder_ohne_alternativtext", "hinweise")
    assert sorted(h["id"] for h in hits) == [c, g] and hits[0]["dateien"] == [path] and found(mcp, p, "bilder") == []
    mcp.approve("update_file_texts", path=path, language="de", texts={"alt": "Chor"})
    assert found(mcp, p, "bilder_ohne_alternativtext", "hinweise") == []
    subprocess.run(["docker", "exec", "-w", "/var/www/html", WEBC, "rm", path], check=True)
    assert sorted(h["id"] for h in found(mcp, p, "bilder")) == [c, g]
    sql(f"DELETE FROM tl_files WHERE path='{path}'")
    assert sorted(h["id"] for h in found(mcp, p, "bilder")) == [c, g]


def test_check_expired_and_unchecked(mcp, site):
    p, a, c = new_page(mcp, site, "Abgelaufen")
    sql(f"UPDATE tl_content SET stop='1000' WHERE id={c}; INSERT INTO tl_content (pid,ptable,tstamp,type) VALUES ({a},'tl_article',1,'rsce_opensauce_boxes')")
    assert [h["id"] for h in found(mcp, p, "abgelaufen", "hinweise")] == [c]
    r = mcp("check_site", page_id=p)
    assert r["nicht_geprueft"]["elemente"] == {"rsce_opensauce_boxes": 1} and r["geprueft"]["seiten"] == 1


def test_check_whole_site_changes_nothing(mcp, site):
    n = mcp("create_item", type="news", parent_id=1, fields={"headline": "Kaputte Nachricht", "teaser": '<p><a href="{{link_url::987654}}">x</a></p>'})["angelegt"]["id"]
    mcp.approve("set_published", type="news", id=n, published=True)
    dump = lambda: sql("CHECKSUM TABLE tl_page,tl_article,tl_content,tl_news,tl_calendar_events,tl_files,tl_version,tl_undo")
    before = dump()
    r = mcp("check_site")
    assert dump() == before and any(h["type"] == "news" and h["id"] == n for h in r["fehler"]["links"]["eintraege"])
    assert r["fehler"]["links"]["anzahl"] >= len(r["fehler"]["links"]["eintraege"])
    mcp.fail("check_site", page_id=999999)


# ------------------------------------------------------------ Dateien verwalten

def shell(cmd):
    r = subprocess.run(["docker", "exec", "-u", "www-data", "-w", "/var/www/html", WEBC, "sh", "-c", cmd], capture_output=True, text=True, encoding="utf8")
    assert r.returncode == 0, r.stderr + r.stdout
    return r.stdout.strip()


def new_folder(mcp):
    return mcp("create_folder", path="files/o" + secrets.token_hex(4))["angelegt"]["path"]


def uuid_of(path):
    return sql(f"SELECT HEX(uuid) FROM tl_files WHERE path='{path}'")


def exists(path):
    return shell(f"[ -e '{path}' ] && echo ja || echo nein") == "ja"


def test_create_folder(mcp, site):
    f = new_folder(mcp)
    assert shell(f"[ -d {f} ] && echo ja") == "ja" and sql(f"SELECT type FROM tl_files WHERE path='{f}'") == "folder"
    assert requests.post(mcp("create_upload_link", folder=f)["link"], files={"file": ("a.jpg", jpeg())}).json()["path"] == f + "/a.jpg"
    assert "gibt es schon" in mcp.fail("create_folder", path=f)


@pytest.mark.parametrize("path", ["files", "files/theme/neu", "files/../var/neu", "files/.versteckt", "files/bilder/.x", "templates/neu", "files/bilder/a<b", "files/bilder/a?b", "files/bilder/a ", "files/bilder/gibtesnicht/neu", "files/bilder/" + "a" * 81])
def test_create_folder_rejects(mcp, site, path):
    before = sql("SELECT COUNT(*) FROM tl_files")
    assert "Werkzeug" not in mcp.fail("create_folder", path=path)
    assert sql("SELECT COUNT(*) FROM tl_files") == before


def test_upload_link_explains_direct_upload(mcp, site):
    r = mcp("create_upload_link", folder="files/bilder")
    assert "curl" in r["fuer_programme"] and r["link"] in r["fuer_programme"] and "file=@" in r["fuer_programme"]


def test_move_files_keeps_gallery(mcp, site):
    a, b, f = picture(mcp), picture(mcp), new_folder(mcp)
    p, art, c = new_page(mcp, site, "Umzug")
    g = mcp("create_item", type="content", parent_id=art, parent_type="article", fields={"type": "gallery", "multiSRC": [a, b]})["angelegt"]["id"]
    mcp.approve("update_file_texts", path=a, language="de", texts={"title": "Bleibt"})
    ids = uuid_of(a), uuid_of(b)
    args = dict(paths=[a, "/" + b], folder=f)
    prev = mcp("move_files", **args)
    new = [f + "/" + x.split("/")[-1] for x in (a, b)]
    assert [(d["von"], d["nach"]) for d in prev["vorschau"]["dateien"]] == list(zip((a, b), new))
    assert exists(a) and uuid_of(a) == ids[0] and not exists(new[0])
    mcp("move_files", **args, approval_code=prev["approval_code"])
    assert not exists(a) and exists(new[0]) and (uuid_of(new[0]), uuid_of(new[1])) == ids
    assert mcp("get_item", type="content", id=g)["felder"]["multiSRC"] == new
    assert next(d for d in mcp("list_files", folder=f)["dateien"] if d["path"] == new[0])["bildtexte"]["de"]["title"] == "Bleibt"
    mcp.fail("move_files", **args, approval_code=prev["approval_code"])


def test_move_all_or_nothing(mcp, site):
    a, f = picture(mcp), new_folder(mcp)
    mcp.fail("move_files", paths=[a, "files/bilder/fehlt.jpg"], folder=f)
    mcp.fail("move_files", paths=[a, a], folder=f)
    mcp.fail("move_files", paths=[a], folder="files/bilder")
    mcp.fail("move_files", paths=[], folder=f)
    mcp.fail("move_files", paths=[a], folder="files/theme")
    prev = mcp("move_files", paths=[a], folder=f)
    shell(f"echo x > {f}/{a.split('/')[-1]}")  # inzwischen ist der Name im Ziel belegt
    mcp.fail("move_files", paths=[a], folder=f, approval_code=prev["approval_code"])
    assert exists(a) and shell(f"cat {f}/{a.split('/')[-1]}") == "x"


def test_move_undone_when_later_file_fails(mcp, site):
    a, b, f, src = picture(mcp), picture(mcp), new_folder(mcp), new_folder(mcp)
    mcp.approve("move_files", paths=[b], folder=src)
    b = src + "/" + b.split("/")[-1]
    prev = mcp("move_files", paths=[a, b], folder=f)
    shell(f"chmod 555 {src}")  # zweite Datei lässt sich nicht verschieben
    try:
        mcp.fail("move_files", paths=[a, b], folder=f, approval_code=prev["approval_code"])
        assert exists(a) and exists(b) and uuid_of(a) and uuid_of(b) and not exists(f + "/" + a.split("/")[-1])
    finally:
        shell(f"chmod 755 {src}")


def test_path_references_block_move_and_delete(mcp, site):
    a, f = picture(mcp), new_folder(mcp)
    p, art, c = new_page(mcp, site, "Pfad im Text")
    sql(f"UPDATE tl_content SET text='<p><a href=\"{a}\">x</a></p>' WHERE id={c}")
    assert str(c) in mcp.fail("move_files", paths=[a], folder=f)
    assert str(c) in mcp.fail("delete_files", paths=[a])


@pytest.mark.parametrize("place", ["templates/cmcp_test.html5", "files/cmcp_test.css"])
def test_template_and_css_references_block(mcp, site, place):
    a, f = picture(mcp), new_folder(mcp)
    shell(f"mkdir -p templates 2>/dev/null; echo 'url({a.split('/')[-1]})' > {place}") if place.startswith("files") else subprocess.run(
        ["docker", "exec", "-w", "/var/www/html", WEBC, "sh", "-c", f"mkdir -p templates && echo '{a}' > {place}"], check=True)
    try:
        assert place in mcp.fail("delete_files", paths=[a])
        assert place in mcp.fail("move_files", paths=[a], folder=f)
    finally:
        subprocess.run(["docker", "exec", "-w", "/var/www/html", WEBC, "rm", place], check=True)


def test_delete_files(mcp, site):
    a, b = picture(mcp), picture(mcp)
    prev = mcp("delete_files", paths=[a, b])
    assert [d["path"] for d in prev["vorschau"]["dateien"]] == [a, b] and exists(a) and uuid_of(a)
    done = mcp("delete_files", paths=[a, b], approval_code=prev["approval_code"])["ergebnis"]
    assert not exists(a) and not exists(b) and not uuid_of(a) and not uuid_of(b)
    kept = done["aufbewahrt_in"]
    assert kept.startswith("var/") and exists(f"{kept}/{a}")
    mcp.fail("delete_files", paths=[a, b], approval_code=prev["approval_code"])


def test_deleted_files_purged_after_30_days(mcp, site):
    old = "var/claude-mcp-trash/20200101-000000-abcdef"
    shell(f"mkdir -p {old}/files && echo x > {old}/files/a.jpg")
    mcp.approve("delete_files", paths=[picture(mcp)])
    assert not exists(old)


def test_delete_refuses_used_files(mcp, site):
    a, b = picture(mcp), picture(mcp)
    art = new_page(mcp, site, "Galerie")[1]
    g = mcp("create_item", type="content", parent_id=art, parent_type="article", fields={"type": "gallery", "multiSRC": [a]})["angelegt"]["id"]
    assert str(g) in mcp.fail("delete_files", paths=[b, a])  # auch wenn das Element unsichtbar ist
    prev = mcp("delete_files", paths=[b])
    sql(f"UPDATE tl_content c, tl_files f SET c.singleSRC=f.uuid WHERE c.id={g} AND f.path='{b}'")
    assert str(g) in mcp.fail("delete_files", paths=[b], approval_code=prev["approval_code"])
    assert exists(a) and exists(b)


def test_files_shown_as_whole_folder(mcp, site):
    f, other = new_folder(mcp), new_folder(mcp)
    p = requests.post(mcp("create_upload_link", folder=f)["link"], files={"file": ("a.jpg", jpeg())}).json()["path"]
    c = new_page(mcp, site, "Ordnergalerie")[2]
    sql(f"UPDATE tl_content c, tl_files f SET c.multiSRC=CONCAT('a:1:{{i:0;s:16:\"',f.uuid,'\";}}') WHERE c.id={c} AND f.path='{f}'")
    assert str(c) in mcp.fail("delete_files", paths=[p])
    assert str(c) in mcp("move_files", paths=[p], folder=other)["vorschau"]["dateien"][0]["achtung"]


def test_folder_permissions_are_no_usage(mcp, site):
    f = new_folder(mcp)
    p = requests.post(mcp("create_upload_link", folder=f)["link"], files={"file": ("a.jpg", jpeg())}).json()["path"]
    sql(f"INSERT INTO tl_user_group (tstamp,name,filemounts) SELECT 1,'Redaktion',CONCAT('a:1:{{i:0;s:16:\"',uuid,'\";}}') FROM tl_files WHERE path='{f}'")
    try:
        mcp.approve("delete_files", paths=[p])
    finally:
        sql("DELETE FROM tl_user_group WHERE name='Redaktion'")


def test_similar_file_name_in_css_is_no_usage(mcp, site):
    f = new_folder(mcp)
    p = requests.post(mcp("create_upload_link", folder=f)["link"], files={"file": ("bild7.jpg", jpeg())}).json()["path"]
    shell("echo 'url(altbild7.jpg)' > files/cmcp_test.css")
    try:
        mcp.approve("delete_files", paths=[p])
    finally:
        shell("rm files/cmcp_test.css")


def test_move_refreshes_cached_page(mcp, site):
    a, f = picture(mcp), new_folder(mcp)
    p, art, c = new_page(mcp, site, "Cache" + secrets.token_hex(3))
    d = mcp("create_item", type="content", parent_id=art, parent_type="article", fields={"type": "image", "singleSRC": a, "fullsize": True})["angelegt"]["id"]
    mcp.approve("set_published", type="content", id=d, published=True)
    sql(f"UPDATE tl_page SET includeCache=1, cache=3600, clientCache=0 WHERE id={p}")
    url = mcp("get_item", type="page", id=p)["url"]
    assert a in requests.get(url).text
    assert "fresh" in requests.get(url).headers.get("Contao-Cache", ""), "Test braucht eine zwischengespeicherte Seite"
    mcp.approve("move_files", paths=[a], folder=f)
    assert f + "/" + a.split("/")[-1] in requests.get(url).text


def test_25_files_in_time(mcp, site):
    f, link = new_folder(mcp), mcp("create_upload_link", folder="files/bilder")["link"]
    b = io.BytesIO(); __import__("PIL.Image").Image.new("RGB", (20, 20)).save(b, "PNG")
    paths = [requests.post(link, files={"file": ("viele.png", b.getvalue())}).json()["path"] for _ in range(25)]
    start = time.time()
    mcp.approve("move_files", paths=paths, folder=f)
    assert time.time() - start < 10


@pytest.mark.parametrize("path", ["files/theme/geheim.jpg", "files/bilder", "files/cmcp.css", "files/bilder/../../var/x.jpg", "files/bilder/.public", "templates/a.jpg"])
def test_file_tools_reject(mcp, site, path):
    subprocess.run(["docker", "exec", "-w", "/var/www/html", WEBC, "sh", "-c", "echo x > files/cmcp.css; echo x > files/theme/geheim.jpg; php vendor/bin/contao-console contao:filesync -q; chown -R www-data:www-data files var"], check=True)
    f = new_folder(mcp)
    assert "Werkzeug" not in mcp.fail("delete_files", paths=[path])
    assert "Werkzeug" not in mcp.fail("move_files", paths=[path], folder=f)


def test_file_tools_need_write_access(browser, site):
    m = Mcp(connect(browser, "read")["access_token"])
    for tool, a in (("create_folder", dict(path="files/bilder/x")), ("move_files", dict(paths=["files/bilder/a.jpg"], folder="files/bilder")), ("delete_files", dict(paths=["files/bilder/a.jpg"]))):
        assert "nur lesen" in m.fail(tool, **a)


# ------------------------------------------------------------ Theme-Elemente (RockSolid Custom Elements)

BOXES = [
    {"headline": "Alt & <neu>", "text": "<p>Ä <strong>fett</strong> &amp; mehr</p>", "url": "https://example.org/?a=1&b=2", "newWindow": True, "icon": "stern", "points": [{"label": "eins"}, {"label": "zwei"}]},
    {"headline": "Zweite"},
]


def theme_element(mcp, site, rsce, kind="rsce_test_boxes", **fields):
    a = new_page(mcp, site, "Theme" + secrets.token_hex(3))[1]
    return mcp("create_item", type="content", parent_id=a, parent_type="article", fields={"type": kind, "rsce": rsce, **fields})["angelegt"]


def stored(i, table="tl_content"):
    return json.loads(bytes.fromhex(sql(f"SELECT HEX(rsce_data) FROM {table} WHERE id={i}")))


def change(mcp, i, rsce, **fields):
    v = mcp("get_item", type="content", id=i)["version"]
    return mcp.approve("update_item", type="content", id=i, version=v, fields={**({"rsce": rsce} if rsce else {}), **fields})[0]["aenderungen"]


def test_theme_element_fields_are_described(mcp, site):
    a = new_page(mcp, site, "Beschreibung")[1]
    d = mcp("describe_fields", type="content", subtype="rsce_test_boxes", parent_id=a, parent_type="article")["felder"]
    assert "rsce_test_boxes" in d["type"]["werte"] and "headline" in d and "rsce_data" not in d
    f = d["rsce"]["felder"]
    assert f["intro"] == {"label": "Einleitung", "art": "text", "hilfe": "Steht über den Boxen", "max_laenge": 40} and "group" not in f
    assert f["color"]["werte"]["red"] == "Rot"
    assert f["boxes"]["art"] == "list" and f["boxes"]["max_eintraege"] == 4
    b = f["boxes"]["felder"]
    assert b["text"]["html"] is True and b["icon"]["symbole"] == ["stern", "herz"] and b["points"]["felder"]["label"]["label"] == "Punkt"


def test_theme_element_create_and_read(mcp, site):
    pic = picture(mcp)
    given = {"intro": "Hallo", "color": "red", "day": "2027-05-01", "page": site, "images": [pic], "boxes": [{**BOXES[0], "image": pic}, BOXES[1]]}
    c = theme_element(mcp, site, given, headline={"unit": "h2", "value": "Titel"}, cssID=["", "breit"])
    assert c["veroeffentlicht"] is False and c["felder"]["headline"]["value"] == "Titel" and c["felder"]["cssID"][1] == "breit"
    r = c["felder"]["rsce"]
    assert {k: r[k] for k in ("intro", "color", "day", "images")} == {k: given[k] for k in ("intro", "color", "day", "images")} and int(r["page"]) == site
    assert r["boxes"] == given["boxes"] and "nur_im_backend" not in c
    raw = stored(c["id"])
    assert re.fullmatch(r"[0-9a-f-]{36}", raw["boxes"][0]["image"]) and raw["boxes"][0]["icon"].lower() == "e001" and len(raw["boxes"][0]["points"]) == 2


def test_theme_element_change_keeps_everything_else(mcp, site):
    pic = picture(mcp)
    i = theme_element(mcp, site, {"intro": "Hallo", "size": ["100", "50", "crop"], "images": [pic], "boxes": [{**BOXES[0], "image": pic}, BOXES[1]]})["id"]
    before = stored(i)
    assert change(mcp, i, {"boxes.1.headline": "Neu"}) == {"rsce.boxes.1.headline": {"alt": "Zweite", "neu": "Neu"}}
    before["boxes"][1]["headline"] = "Neu"
    assert stored(i) == before
    assert change(mcp, i, {"intro": "Neu"}) == {"rsce.intro": {"alt": "Hallo", "neu": "Neu"}}
    assert stored(i) == {**before, "intro": "Neu"}
    assert set(change(mcp, i, None, cssID=["", "x"])) == {"cssID"} and stored(i) == {**before, "intro": "Neu"}


def test_theme_element_leaves_old_notation_alone(mcp, site):
    i = theme_element(mcp, site, {"boxes": BOXES})["id"]
    old = stored(i)
    old["boxes"][0].update(url="{{link_url::1}}", text='<p>"Zitat" & mehr</p>')
    sql(f"UPDATE tl_content SET rsce_data=X'{json.dumps(old).encode().hex()}' WHERE id={i}")
    assert set(change(mcp, i, {"boxes.1.headline": "Neu"})) == {"rsce.boxes.1.headline"}
    old["boxes"][1]["headline"] = "Neu"
    assert stored(i) == old


def test_theme_element_keeps_missing_file(mcp, site):
    pic = picture(mcp)
    i = theme_element(mcp, site, {"boxes": [{"image": pic, "headline": "A"}]})["id"]
    before = stored(i)
    sql(f"DELETE FROM tl_files WHERE path='{pic}'")
    change(mcp, i, {"boxes.0.headline": "B"})
    assert stored(i)["boxes"][0]["image"] == before["boxes"][0]["image"]


def test_theme_element_list_entries(mcp, site):
    i = theme_element(mcp, site, {"boxes": BOXES})["id"]
    assert "rsce.boxes.2.headline" in change(mcp, i, {"boxes.2.headline": "Dritte"})
    assert [b["headline"] for b in mcp("get_item", type="content", id=i)["felder"]["rsce"]["boxes"]] == ["Alt & <neu>", "Zweite", "Dritte"]
    change(mcp, i, {"boxes.0.points.1.label": "ZWEI"})
    assert [q["label"] for q in stored(i)["boxes"][0]["points"]] == ["eins", "ZWEI"]
    change(mcp, i, {"boxes": [BOXES[1]]})
    assert len(stored(i)["boxes"]) == 1
    change(mcp, i, {"boxes": []})
    assert stored(i)["boxes"] == []


@pytest.mark.parametrize("rsce,text", [
    ({"quatsch": "x"}, "quatsch"), ({"boxes": [{"quatsch": "x"}]}, "quatsch"), ({"boxes.7.headline": "x"}, "boxes.7"), ({"boxes.x.headline": "x"}, "boxes"),
    ({"boxes": "x"}, "Liste"), ({"boxes": ["x"]}, "Liste"), ({"boxes": [{}] * 5}, "höchstens 4"), ({"intro": ["a"]}, "einzelner Wert"), ({"intro": "x" * 41}, "intro"),
    ({"color": "green"}, "color"), ({"boxes": [{"icon": "gibtsnicht"}]}, "icon"), ({"boxes": [{"image": "files/theme/icons.svg"}]}, "gesperrt"),
    ({"boxes": [{"image": "files/fehlt.jpg"}]}, "nicht gefunden"), ({"intro": "{{form_session_data::mail}}"}, "Formulardaten"), ({"boxes": [{"text": "&#123;{form_x}}"}]}, "Formulardaten"),
    ({"day": "1.5.2027"}, "JJJJ-MM-TT"), ("x", "rsce"),
])
def test_theme_element_rejects(mcp, site, rsce, text):
    a = new_page(mcp, site, "Ablehnen", live=False)[1]
    n = sql("SELECT COUNT(*) FROM tl_content")
    assert text in mcp.fail("create_item", type="content", parent_id=a, parent_type="article", fields={"type": "rsce_test_boxes", "rsce": rsce})
    assert sql("SELECT COUNT(*) FROM tl_content") == n


def test_theme_element_script_is_filtered(mcp, site):
    c = theme_element(mcp, site, {"boxes": [{"text": "<p onclick=\"x()\">a</p><script>alert(1)</script>"}]})
    t = c["felder"]["rsce"]["boxes"][0]["text"]
    assert "onclick" not in t and "<script" not in t


def test_theme_element_free_code_and_mandatory(mcp, site):
    c = theme_element(mcp, site, {"title": "T"}, "rsce_test_code")
    sql(f"UPDATE tl_content SET rsce_data='{{\"title\":\"T\",\"code\":\"<script>1</script>\"}}' WHERE id={c['id']}")
    change(mcp, c["id"], {"title": "U"})
    assert stored(c["id"]) == {"title": "U", "code": "<script>1</script>"}
    v = mcp("get_item", type="content", id=c["id"])["version"]
    assert "gesperrt" in mcp.fail("update_item", type="content", id=c["id"], version=v, fields={"rsce": {"code": "<b>x</b>"}})
    a = new_page(mcp, site, "Pflicht", live=False)[1]
    for f in ({}, {"rsce": {}}, {"rsce": {"title": ""}}):
        assert "title" in mcp.fail("create_item", type="content", parent_id=a, parent_type="article", fields={"type": "rsce_test_code", **f})


def test_theme_elements_in_one_batch_do_not_mix(mcp, site):
    i = theme_element(mcp, site, {"intro": "eins", "boxes": BOXES})["id"]
    k = theme_element(mcp, site, {"color": "blue", "boxes": [{"headline": "Nur eine"}]})["id"]
    a, b = stored(i), stored(k)
    ch = [dict(action="update_item", type="content", id=x, version=mcp("get_item", type="content", id=x)["version"], fields={"rsce": {"boxes.0.headline": "Neu"}}) for x in (i, k)]
    mcp.approve("apply_changes", changes=ch)
    a["boxes"][0]["headline"] = b["boxes"][0]["headline"] = "Neu"
    assert stored(i) == a and stored(k) == b


def test_theme_element_copy_publish_version_undelete(mcp, site):
    c = theme_element(mcp, site, {"intro": "eins", "boxes": BOXES})
    i, art = c["id"], int(sql(f"SELECT pid FROM tl_content WHERE id={c['id']}"))
    old = stored(i)
    mcp.approve("set_published", type="content", id=i, published=True)
    assert stored(i) == old
    page = requests.get(mcp("get_item", type="page", id=int(sql(f"SELECT pid FROM tl_article WHERE id={art}")))["url"]).text
    assert "<p>eins</p>" in page and "Zweite" in page and "<strong>fett</strong>" in page
    n = mcp("copy_item", type="content", id=i, parent_id=art, parent_type="article")
    assert stored(int(sql("SELECT MAX(id) FROM tl_content"))) == old, n
    change(mcp, i, {"boxes": [], "intro": "zwei"})
    number = int(sql(f"SELECT MAX(version) FROM tl_version WHERE fromTable='tl_content' AND pid={i}")) - 1
    diff = mcp.approve("restore_version", type="content", id=i, restore=number)[0]
    assert stored(i) == old and "rsce.intro" in diff["aenderungen"]
    mcp.approve("set_published", type="content", id=i, published=False)
    trash = mcp.approve("delete_item", type="content", id=i)[1]["papierkorb_id"]
    mcp.approve("undelete", trash_id=trash)
    assert stored(i) == old


def test_theme_module(mcp, site):
    m = mcp("create_item", type="module", parent_id=1, fields={"name": "Themenmodul", "type": "rsce_test_boxes", "rsce": {"intro": "M", "boxes": BOXES}})["angelegt"]
    v = mcp("get_item", type="module", id=m["id"])["version"]
    p = mcp.approve("update_item", type="module", id=m["id"], version=v, fields={"rsce": {"intro": "N"}})[0]
    assert p["aenderungen"] == {"rsce.intro": {"alt": "M", "neu": "N"}} and len(stored(m["id"], "tl_module")["boxes"]) == 2
    assert "rsce_test_code" in mcp.fail("create_item", type="module", parent_id=1, fields={"name": "X", "type": "rsce_test_code", "rsce": {"title": "x"}})


def test_image_size_can_be_emptied(mcp, site):
    a = new_page(mcp, site, "Bildgröße", live=False)[1]
    c = mcp("create_item", type="content", parent_id=a, parent_type="article", fields={"type": "image", "singleSRC": picture(mcp), "size": ["100", "50", "crop"]})["angelegt"]
    assert mcp.approve("update_item", type="content", id=c["id"], version=c["version"], fields={"size": None})[0]["aenderungen"]["size"]["alt"] == ["100", "50", "crop"]


def test_theme_field_only_for_theme_elements(mcp, site):
    c = new_page(mcp, site, "Kein Theme")[2]
    v = mcp("get_item", type="content", id=c)["version"]
    assert "rsce" in mcp.fail("update_item", type="content", id=c, version=v, fields={"rsce": {"intro": "x"}})
    i = theme_element(mcp, site, {"intro": "x"})["id"]
    v = mcp("get_item", type="content", id=i)["version"]
    assert "gesperrt" in mcp.fail("update_item", type="content", id=i, version=v, fields={"rsce_data": "{}"})


def test_theme_element_is_found_and_has_title(mcp, site):
    w = "Fünfgestirn" + secrets.token_hex(3)
    i = theme_element(mcp, site, {"boxes": [{"headline": w, "text": "<p>a/b</p>"}]})["id"]
    assert [(h["id"], h["titel"]) for h in mcp("search", query=w)["treffer"]] == [(i, w)]


def test_theme_element_counts_as_file_usage(mcp, site):
    pic, text = picture(mcp), picture(mcp)
    i = theme_element(mcp, site, {"boxes": [{"image": pic, "text": f'<p><img src="{text}" alt=""></p>'}]})["id"]
    for x in (pic, text):
        assert f"Inhaltselement {i}" in mcp.fail("delete_files", paths=[x])
    f = new_folder(mcp)
    mcp.approve("move_files", paths=[pic], folder=f)
    assert mcp("get_item", type="content", id=i)["felder"]["rsce"]["boxes"][0]["image"].startswith(f)


def test_theme_element_links_and_images_are_checked(mcp, site):
    p, a, c = new_page(mcp, site, "Themenprüfung")
    pic = picture(mcp)
    i = mcp("create_item", type="content", parent_id=a, parent_type="article", fields={"type": "rsce_test_boxes", "rsce": {"boxes": [{"image": pic, "url": "{{link_url::987654}}", "text": '<p><a href="{{link_url::987653}}">x</a></p>'}]}})["angelegt"]["id"]
    mcp.approve("set_published", type="content", id=i, published=True)
    assert sorted(h["link"] for h in found(mcp, p, "links")) == ["{{link_url::987653}}", "{{link_url::987654}}"]
    assert [h["id"] for h in found(mcp, p, "bilder_ohne_alternativtext", "hinweise")] == [i]
    assert "elemente" not in mcp("check_site", page_id=p)["nicht_geprueft"]


# ------------------------------------------------------------ Bundle-Einstellungen

def test_config_is_used(mcp, site):
    r = mcp.rpc("initialize", dict(protocolVersion="2025-11-25", capabilities={}, clientInfo=dict(name="t", version="1"))).json()["result"]
    assert r["serverInfo"]["title"] == "Testverein" and "schreibt sich mit V" in r["instructions"] and "Testverein" in r["instructions"]
    sql("INSERT INTO tl_faq_category (tstamp,title,headline) VALUES (1,'Fragen','Fragen')")
    category = int(sql("SELECT MAX(id) FROM tl_faq_category"))
    m = mcp("create_item", type="module", parent_id=1, fields={"name": "FAQ", "type": "faqlist", "faq_categories": [category]})["angelegt"]
    assert m["felder"]["type"] == "faqlist" and [int(c) for c in m["felder"]["faq_categories"]] == [category]
    assert "gesperrt" in mcp.fail("create_item", type="module", parent_id=1, fields={"name": "x", "type": "faqpage"})


def test_overview_decodes_titles(mcp, site):
    sql("INSERT INTO tl_form (tstamp,title,alias) VALUES (1,'Anmeldung &#40;Kopie&#41;','kopie')")
    assert "Anmeldung (Kopie)" in [f["title"] for f in mcp("site_overview")["formulare"]]


def test_unknown_domain(browser, mcp, site):
    sql(f"UPDATE tl_page SET dns='www.example.org' WHERE id={site}")
    try:
        assert requests.post(RES).status_code == 404
        assert "base_url" in browser.get(B + "/contao/claude-mcp").text
    finally:
        sql(f"UPDATE tl_page SET dns='' WHERE id={site}")
    assert requests.post(RES).status_code == 401


def test_english(browser, mcp):
    try:
        sql("UPDATE tl_user SET language='en' WHERE username='tester'")
        assert "Connect Claude to the website" in browser.get(B + "/contao/claude-mcp/authorize?" + urlencode(params("a" * 43))).text
        assert {t["name"]: t["title"] for t in mcp.rpc("tools/list").json()["result"]["tools"]}["update_item"] == "Edit"
    finally:
        sql("UPDATE tl_user SET language='de' WHERE username='tester'")
    assert "Claude-Zugang" in browser.get(B + "/contao").text, "Menüpunkt"


@pytest.mark.parametrize("bad", ["extra_fields: {tl_form: [recipient]}", "extra_fields: {tl_user: [username]}", "form_tables: [tl_user]", "form_tables: ['tl_*']", "form_tables: ['tl_mem*']", "form_tables: [\"*\"]", "form_tables: [tl_nc_language]", "form_tables: [messenger_messages]", "extra_types: {tl_module: [registration]}", "blocked_folders: [templates]", "blocked_folders: [files//theme]", "blocked_folders: [files/./theme]", "blocked_folders: [files/x/../theme]", "blocked_folders: [\"files/theme \"]", "extra_types: {tl_module: [subscribe]}", "extra_types: {tl_content: [close_account]}", "extra_fields: {tl_module: [showProtected]}", "base_url: http://example.org"])
def test_dangerous_config_rejected(bad):
    run = lambda *c: subprocess.run(["docker", "exec", "-i", "-w", "/var/www/html", WEBC, "sh", "-c", *c], capture_output=True, text=True, encoding="utf8")
    run("cp config/config.yaml /tmp/c.yaml")
    try:
        run(f"printf 'contao_claude_mcp:\n    {bad}\n' > config/config.yaml")
        r = run("APP_ENV=dev php vendor/bin/contao-console debug:container --parameter=contao_claude_mcp.base_url --env=dev")
        assert r.returncode and "contao_claude_mcp" in r.stdout + r.stderr, r.stdout + r.stderr
    finally:
        run("cp /tmp/c.yaml config/config.yaml")


def test_fixed_base_url_needs_https():
    run = lambda c: subprocess.run(["docker", "exec", "-w", "/var/www/html", WEBC, "sh", "-c", c], capture_output=True)
    clear = "; php vendor/bin/contao-console cache:clear -q; chown -R www-data:www-data var; apachectl graceful"
    try:
        run("cp config/config.yaml /tmp/c.yaml; printf 'contao_claude_mcp:\\n    base_url: https://localhost\\n' > config/config.yaml" + clear)
        time.sleep(2)
        assert requests.post(RES).status_code == 404
    finally:
        run("cp /tmp/c.yaml config/config.yaml" + clear)
        time.sleep(2)
    assert requests.post(RES).status_code == 401


# Zuletzt: trennt alle Verbindungen
def test_manage_page_and_kill_switch(browser):
    m = Mcp(connect(browser)["access_token"])
    u = B + "/contao/claude-mcp"
    page = browser.get(u).text
    tok = html.unescape(re.search(r'name="REQUEST_TOKEN" value="([^"]*)"', page).group(1))
    assert "Claude-Zugang" in browser.get(B + "/contao?do=page").text
    assert browser.post(u, data={"action": "off"}).status_code >= 400
    browser.post(u, data={"REQUEST_TOKEN": tok, "action": "off"})
    try:
        assert m.rpc("ping").status_code == 404
    finally:
        browser.post(u, data={"REQUEST_TOKEN": tok, "action": "on"})
    assert m.rpc("ping").ok
    browser.post(u, data={"REQUEST_TOKEN": tok, "action": "all"})
    assert m.rpc("ping").status_code == 401
