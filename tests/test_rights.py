"""Redakteure mit eigenen Contao-Rechten, Tabellen anderer Erweiterungen, Protokoll, Dateien, Backend-Seite.
Aufruf wie test_mcp.py, gegen dasselbe Wegwerf-Contao (start.sh full)."""
import base64, html, os, re, secrets, subprocess, sys
from urllib.parse import unquote, urlencode

import pytest, requests

sys.path.insert(0, os.path.dirname(__file__))
from test_mcp import B, RES, WEBC, Mcp, browser, connect, consent, mcp, params, site, sql  # noqa: F401


def ser(items):
    return "a:%d:{%s}" % (len(items), "".join(f'i:{i};s:{len(str(v).encode())}:"{v}";' for i, v in enumerate(items)))


def sh(cmd):
    r = subprocess.run(["docker", "exec", "-u", "www-data", "-w", "/var/www/html", WEBC, "sh", "-c", cmd], capture_output=True, text=True, encoding="utf8")
    assert r.returncode == 0, r.stdout[-800:] + r.stderr[-800:]
    return r.stdout


COLUMNS = None
RUN = secrets.token_hex(4)  # Seiten früherer Läufe auseinanderhalten


def user(rights, **perm):
    """Legt eine Benutzergruppe mit genau diesen Rechten und einen Benutzer darin an."""
    global COLUMNS
    COLUMNS = COLUMNS or set(sql("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='contao' AND TABLE_NAME='tl_user_group'").split())
    name = "red" + secrets.token_hex(4)
    perm["claudemcp"] = rights
    if "newp" in COLUMNS:  # 5.3 kennt „anlegen/löschen“ je Bereich, 5.7 ein gemeinsames Feld cud
        for table, col in (("tl_news_archive", "newp"), ("tl_faq_category", "faqp"), ("tl_form", "formp")):
            ops = [c.split("::")[1] for c in perm.get("cud", []) if c.startswith(table + "::")]
            ops and perm.update({col: ops})
    perm = {k: v for k, v in perm.items() if k in COLUMNS}
    gid = int(sql("INSERT INTO tl_user_group (tstamp,name,%s) VALUES (1,'%s',%s); SELECT LAST_INSERT_ID()" % (",".join(perm), name, ",".join("'%s'" % (v if isinstance(v, str) else ser(v)) for v in perm.values()))))
    sh(f"php vendor/bin/contao-console contao:user:create --username={name} --name={name} --email={name}@example.org --password=Testpasswort123 --language=de --group={gid} --no-interaction")
    sql(f"UPDATE tl_user SET inherit='group', `groups`='{ser([gid])}' WHERE username='{name}'")
    return name, gid


def login(name):
    s = requests.Session()
    s.headers.update({"Origin": B, "Sec-Fetch-Site": "same-origin"})
    r = s.get(B + "/contao/login")
    f = {k: html.unescape(v) for k, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', r.text)}
    r = s.post(r.url, data={**f, "username": name, "password": "Testpasswort123"})
    assert "/contao/login" not in r.url, r.text[:800]
    return s


def new(mcp, **a):
    return mcp("create_item", **a)["angelegt"]


def show(mcp, *items):
    mcp.approve("apply_changes", changes=[dict(action="set_published", type=t, id=i, published=True) for t, i in items])


@pytest.fixture(scope="session")
def pages(mcp, site):
    """Zwei Seiten mit je einem Artikel und Text: „eigene“ ist freigegeben, „fremde“ nicht."""
    out = {}
    for key in ("eigene", "fremde"):
        p = new(mcp, type="page", parent_id=site, fields={"title": "Zebra " + key, "alias": key + RUN})
        a = p["enthaelt"]["article"][0]["id"]
        c = new(mcp, type="content", parent_id=a, parent_type="article", fields={"type": "text", "text": f"<p>Zebratext {key}</p>"})
        show(mcp, ("page", p["id"]), ("article", a), ("content", c["id"]))
        out[key] = dict(page=p["id"], article=a, content=c["id"])
    # Gruppenrechte wie im Seitenbaum üblich: Eigentümer und Gruppe dürfen alles, die Welt nichts
    return out


MODULES = ["page", "article", "news", "files", "undo", "rezepte", "faq"]
CUD = [f"{t}::{o}" for t in ("tl_page", "tl_article", "tl_content", "tl_news", "tl_news_archive", "tl_faq", "tl_rezept_sammlung", "tl_rezept", "tl_files") for o in ("create", "update", "delete")]


@pytest.fixture(scope="session")
def editor(pages, mcp):
    """Redakteurin mit einer Seite, einem Nachrichtenarchiv und einem Ordner. Darf nicht veröffentlichen und nicht löschen."""
    sql("INSERT IGNORE INTO tl_news_archive (id,tstamp,title,jumpTo) VALUES (77,1,'Intern',1)")
    sh("mkdir -p files/redaktion files/fremd && echo x > files/fremd/x.jpg && php vendor/bin/contao-console contao:filesync -q")
    mounts = [sql(f"SELECT HEX(uuid) FROM tl_files WHERE path='files/redaktion'")]
    fields = ["tl_content::type", "tl_content::text", "tl_content::headline", "tl_content::invisible", "tl_article::title", "tl_news::headline", "tl_news::alias", "tl_news::teaser", "tl_news::published", "tl_news::date", "tl_news::time", "tl_files::meta"]
    name, gid = user(["connect", "write"], modules=MODULES, pagemounts=[pages["eigene"]["page"]], alpty=["regular"], elements=["text", "headline"], fields=fields, alexf=fields,
                     news=[1], cud=CUD, fop=["f1", "f2", "f3"], filemounts=[])
    sql(f"UPDATE tl_user_group SET filemounts=CONCAT('a:1:{{i:0;s:16:\"', UNHEX('{mounts[0]}'), '\";}}') WHERE id={gid}")
    sql(f"UPDATE tl_page SET includeChmod=1, cuser=1, cgroup={gid}, chmod='{ser(['u1','u2','u3','u4','u5','u6','g1','g2','g3','g4','g5','g6'])}' WHERE id={pages['eigene']['page']}")
    s = login(name)
    m = Mcp(connect(s)["access_token"])
    m.s, m.name, m.gid = s, name, gid
    return m


def tools(m):
    return {t["name"]: t for t in m.rpc("tools/list").json()["result"]["tools"]}


# ------------------------------------------------------------ Wer darf Claude verbinden?

def test_without_right_no_access(site):
    name, _ = user([], modules=MODULES)
    s = login(name)
    assert s.get(B + "/contao/claude-mcp/authorize?" + urlencode(params("a" * 43))).status_code == 403
    assert s.get(B + "/contao/claude-mcp").status_code == 403
    assert "claude-mcp" not in s.get(B + "/contao").text


def test_connect_only_reads(pages):
    name, _ = user(["connect"], modules=["page", "article"], pagemounts=[pages["eigene"]["page"]])
    s = login(name)
    page = s.get(B + "/contao/claude-mcp/authorize?" + urlencode(params("a" * 43))).text
    assert 'value="read" checked' in page and 'value="write"' not in page
    m = Mcp(connect(s, scope="write")["access_token"])  # Schreiben im Formular untergeschoben
    assert all(t["annotations"]["readOnlyHint"] for t in tools(m).values())
    m.fail("update_item", type="content", id=pages["eigene"]["content"], version="x", fields={"text": "x"})


def test_right_removed_ends_access_at_once(pages):
    name, gid = user(["connect", "write"], modules=["page", "article"], pagemounts=[pages["eigene"]["page"]])
    m = Mcp(connect(login(name))["access_token"])
    m("site_overview")
    sql(f"UPDATE tl_user_group SET claudemcp='{ser(['write'])}' WHERE id={gid}")
    r = m.rpc("tools/call", dict(name="site_overview", arguments={}))
    assert "result" not in r.json() or r.json()["result"]["isError"]


# ------------------------------------------------------------ Lesen

def test_editor_sees_only_own_area(editor, mcp, pages):
    o = editor("site_overview")
    assert o["zugang"]["administrator"] is False and o["zugang"]["darf"] == ["connect", "write"]
    assert [p["id"] for p in o["zugang"]["seiten"]] == [pages["eigene"]["page"]]
    assert [a["id"] for a in o["nachrichtenarchive"]] == [1] and o["formulare"] == [] and o["themes"] == []
    assert {t["ort"].split(" >")[0] for t in editor("search", query="Zebratext")["treffer"]} and {t["id"] for t in editor("search", query="Zebratext")["treffer"]} == {pages["eigene"]["content"]}
    assert len(mcp("search", query="Zebratext")["treffer"]) >= 2
    for t, i in (("page", pages["fremde"]["page"]), ("article", pages["fremde"]["article"]), ("content", pages["fremde"]["content"]), ("news_archive", 77), ("form", 1), ("theme", 1)):
        assert "nicht sehen" in editor.fail("get_item", type=t, id=i)
    assert editor("get_item", type="content", id=pages["eigene"]["content"])["felder"]["text"]
    editor.fail("list_items", type="news", parent_id=77)
    editor.fail("list_versions", type="content", id=pages["fremde"]["content"])
    assert str(pages["fremde"]["page"]) not in [str(e["id"]) for e in editor("list_items", type="page")["eintraege"]]


# ------------------------------------------------------------ Schreiben

def test_editor_writes_within_rights(editor, pages):
    p = pages["eigene"]
    c = new(editor, type="content", parent_id=p["article"], parent_type="article", fields={"type": "text", "text": "<p>Von der Redaktion</p>"})
    assert c["veroeffentlicht"] is False
    editor.approve("update_item", type="content", id=c["id"], version=c["version"], fields={"text": "<p>Neu</p>"})
    assert "<p>Neu</p>" in editor("get_item", type="content", id=c["id"])["felder"]["text"]
    n = new(editor, type="news", parent_id=1, fields={"headline": "Redaktion " + c["version"][:4]})
    assert n["veroeffentlicht"] is False
    # fremder Bereich, nicht freigegebenes Feld, nicht freigegebenes Element
    editor.fail("create_item", type="content", parent_id=pages["fremde"]["article"], parent_type="article", fields={"type": "text", "text": "x"})
    editor.fail("create_item", type="news", parent_id=77, fields={"headline": "x"})
    editor.fail("move_item", type="content", id=c["id"], parent_id=pages["fremde"]["article"], parent_type="article")
    editor.fail("create_item", type="content", parent_id=p["article"], parent_type="article", fields={"type": "html", "html": "x"})
    now = editor("get_item", type="content", id=c["id"])
    editor.fail("update_item", type="content", id=c["id"], version=now["version"], fields={"cssID": ["x", "y"]})


def test_publish_and_delete_need_own_right(editor, pages):
    t = tools(editor)
    assert "update_item" in t and not {"set_published", "delete_item", "delete_files", "create_backup"} & set(t)
    c = pages["eigene"]["content"]
    editor.fail("set_published", type="content", id=c, published=False)
    editor.fail("delete_item", type="content", id=c)
    assert "Recht" in editor.fail("apply_changes", changes=[dict(action="set_published", type="content", id=c, published=False)])
    assert sql(f"SELECT invisible FROM tl_content WHERE id={c}") in ("", "0")


def test_publish_and_delete_with_right(editor, pages):
    old = sql(f"SELECT claudemcp FROM tl_user_group WHERE id={editor.gid}")
    c = new(editor, type="content", parent_id=pages["eigene"]["article"], parent_type="article", fields={"type": "text", "text": "<p>weg</p>"})
    sql(f"UPDATE tl_user_group SET claudemcp='{ser(['connect', 'write', 'publish', 'delete'])}' WHERE id={editor.gid}")
    try:
        editor.approve("set_published", type="content", id=c["id"], published=True)
        editor.approve("set_published", type="content", id=c["id"], published=False)
        _, r = editor.approve("delete_item", type="content", id=c["id"])
        assert {e["von"] for e in editor("list_trash")["papierkorb"]} == {editor.name}
        editor.approve("undelete", trash_id=r["papierkorb_id"])
        assert sql(f"SELECT COUNT(*) FROM tl_content WHERE id={c['id']}") == "1"
    finally:
        sql(f"UPDATE tl_user_group SET claudemcp='{old}' WHERE id={editor.gid}")


def test_never_public_without_right_to_hide(editor, pages):
    """Ohne Recht auf „unsichtbar“ darf Neues nicht in einem öffentlichen Artikel landen."""
    old = sql(f"SELECT alexf FROM tl_user_group WHERE id={editor.gid}")
    sql(f"UPDATE tl_user_group SET alexf='{ser(['tl_content::type', 'tl_content::text'])}' WHERE id={editor.gid}")
    try:
        n = sql("SELECT COUNT(*) FROM tl_content")
        a = dict(type="content", parent_id=pages["eigene"]["article"], parent_type="article", fields={"type": "text", "text": "<p>offen</p>"})
        assert "sofort öffentlich" in editor.fail("create_item", **a)
        assert sql("SELECT COUNT(*) FROM tl_content") == n
        sql(f"UPDATE tl_article SET published=0 WHERE id={a['parent_id']}")
        r = editor("create_item", **a)
        assert "erscheint, sobald" in r["hinweis"] and "noch unsichtbar" not in r["hinweis"]
    finally:
        sql(f"UPDATE tl_article SET published=1 WHERE id={pages['eigene']['article']}")
        sql(f"UPDATE tl_user_group SET alexf='{old}' WHERE id={editor.gid}")


def test_publish_needs_contao_field_too(editor, pages):
    """Das Claude-Recht allein genügt nicht, wenn Contao das Feld „unsichtbar“ sperrt."""
    old = sql(f"SELECT CONCAT(HEX(alexf), ' ', HEX(claudemcp)) FROM tl_user_group WHERE id={editor.gid}").split()
    c = pages["eigene"]["content"]
    sql(f"UPDATE tl_user_group SET alexf='{ser(['tl_content::type', 'tl_content::text'])}', claudemcp='{ser(['connect', 'write', 'publish'])}' WHERE id={editor.gid}")
    try:
        editor.fail("set_published", type="content", id=c, published=False)
        editor.fail("apply_changes", changes=[dict(action="set_published", type="content", id=c, published=False)])
        assert sql(f"SELECT invisible FROM tl_content WHERE id={c}") in ("", "0")
    finally:
        sql(f"UPDATE tl_user_group SET alexf=UNHEX('{old[0]}'), claudemcp=UNHEX('{old[1]}') WHERE id={editor.gid}")


def test_editor_preview_without_public_link(editor, pages):
    r = editor("preview_link", type="page", id=pages["eigene"]["page"])
    assert "preview.php" in r["vorschau"] and "Anmeldung" in r["hinweis"]
    assert requests.get(r["vorschau"], allow_redirects=False).status_code in (302, 303)


# ------------------------------------------------------------ Dateien

PNG = base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==")
b64 = lambda b: base64.b64encode(b).decode()


def test_editor_files(editor):
    paths = str(editor("list_files", folder="files"))
    assert "files/redaktion" in paths and "files/fremd" not in paths
    editor.fail("create_folder", path="files/fremd/neu")
    editor.fail("create_upload_link", folder="files/fremd")
    editor.fail("upload_file", folder="files/fremd", name="a.png", data=b64(PNG))
    p = editor("upload_file", folder="files/redaktion", name="Bild.png", data=b64(PNG))["angelegt"]["path"]
    editor.approve("update_file_texts", path=p, language="de", texts={"alt": "Bild"})
    editor.fail("update_file_texts", path="files/fremd/x.jpg", language="de", texts={"alt": "Bild"})
    editor.fail("move_files", paths=[p], folder="files/fremd")
    editor.fail("move_files", paths=["files/fremd/x.jpg"], folder="files/redaktion")
    # ein vorher erzeugter Link gilt nicht mehr, sobald das Recht fehlt
    link = editor("create_upload_link", folder="files/redaktion")["link"]
    old = sql(f"SELECT fop FROM tl_user_group WHERE id={editor.gid}")
    sql(f"UPDATE tl_user_group SET fop='{ser(['f2'])}' WHERE id={editor.gid}")
    try:
        assert requests.post(link, files={"file": ("b.png", PNG)}).status_code >= 400
    finally:
        sql(f"UPDATE tl_user_group SET fop='{old}' WHERE id={editor.gid}")


def test_upload_link_is_logged_and_needs_write(editor):
    link = editor("create_upload_link", folder="files/redaktion")["link"]
    assert requests.post(link, files={"file": ("link.png", PNG)}).ok
    assert sql("SELECT username,tool,status FROM tl_claude_mcp_log ORDER BY id DESC LIMIT 1") == f"{editor.name}\tupload\tdone"
    old = sql(f"SELECT claudemcp FROM tl_user_group WHERE id={editor.gid}")
    sql(f"UPDATE tl_user_group SET claudemcp='{ser(['connect'])}' WHERE id={editor.gid}")
    try:
        assert requests.post(link, files={"file": ("link2.png", PNG)}).status_code == 403
    finally:
        sql(f"UPDATE tl_user_group SET claudemcp='{old}' WHERE id={editor.gid}")


def test_svg_is_cleaned(mcp):
    svg = b'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 9 9"><script>alert(1)</script><rect width="9" height="9" onclick="x()"/><image href="https://example.org/a.png"/></svg>'
    p = mcp("upload_file", folder="files/bilder", name="logo.svg", data=b64(svg))["angelegt"]["path"]
    out = sh(f"cat {p}")
    assert "<rect" in out and "script" not in out and "onclick" not in out and "example.org" not in out


@pytest.mark.parametrize("name,data", [("a.php", b"<?php"), ("a.svg", b"<html></html>"), ("a.html", b"<p>x</p>"), ("a.docx", b"kein Word"), ("a.mp4", PNG[:0] + b"x")])
def test_upload_rejects(mcp, name, data):
    mcp.fail("upload_file", folder="files/bilder", name=name, data=b64(data))


def test_rename_and_move_folder_keep_references(mcp, pages):
    d = "files/o" + secrets.token_hex(4)
    mcp("create_folder", path=d)
    f = mcp("upload_file", folder=d, name="alt.png", data=b64(PNG))["angelegt"]["path"]
    c = new(mcp, type="content", parent_id=pages["eigene"]["article"], parent_type="article", fields={"type": "image", "singleSRC": f})
    v, r = mcp.approve("rename_file", path=f, name="Neuer Name")
    assert r["dateien"][0]["nach"] == d + "/neuer-name.png" and r["dateien"][0]["verwendet_in"]
    v, r = mcp.approve("rename_file", path=d, name=d[6:] + "-neu")
    mcp("create_folder", path=d + "-ziel")
    mcp.approve("move_files", paths=[d + "-neu"], folder=d + "-ziel")
    want = f"{d}-ziel/{d[6:]}-neu/neuer-name.png"
    assert mcp("get_item", type="content", id=c["id"])["felder"]["singleSRC"] == want
    sh(f"test -f {want}")
    mcp.fail("move_files", paths=[d + "-ziel"], folder=f"{d}-ziel/{d[6:]}-neu")
    mcp.fail("rename_file", path="files", name="x")
    mcp.fail("rename_file", path="files/theme", name="x")
    assert mcp("rename_file", path=want, name="../x")["vorschau"]["dateien"][0]["nach"] == want.replace("neuer-name", "x"), "bleibt im Ordner"
    mcp.fail("rename_file", path=d + "-ziel", name="../x")


# ------------------------------------------------------------ Tabellen anderer Erweiterungen

def test_extension_tables(mcp):
    o = mcp("site_overview")["typen"]
    assert {"tl_rezept_sammlung", "tl_rezept", "tl_rezept_zutat"} <= set(o) and "tl_geheim" not in o
    mcp.fail("list_items", type="tl_geheim")
    f = str(mcp("describe_fields", type="tl_rezept_sammlung"))
    assert "title" in f and "api_key" not in f
    s = new(mcp, type="tl_rezept_sammlung", fields={"title": "Suppen"})
    assert s["veroeffentlicht"] is False and "streng-geheim" not in str(s)
    assert "api_key" in mcp.fail("create_item", type="tl_rezept_sammlung", fields={"title": "x", "api_key": "y"})
    a = new(mcp, type="tl_rezept", parent_id=s["id"], fields={"name": "Borschtsch", "zubereitung": "<p>Rote Bete</p>", "geprueft_am": "2026-12-01"})
    b = new(mcp, type="tl_rezept", parent_id=s["id"], fields={"name": "Soljanka"})
    assert a["veroeffentlicht"] is False and a["felder"]["geprueft_am"] == "2026-12-01"
    mcp.approve("move_item", type="tl_rezept", id=b["id"], parent_id=s["id"], after_id=0)
    assert [e["id"] for e in mcp("list_items", type="tl_rezept", parent_id=s["id"])["eintraege"]] == [b["id"], a["id"]]
    mcp.fail("create_item", type="tl_rezept", parent_id=s["id"], fields={"name": "x", "portionen": "viele"})
    assert mcp("search", query="Rote Bete")["treffer"][0]["type"] == "tl_rezept" if "tl_rezept" in str(mcp("search", query="Rote Bete")) else mcp("search", query="Rote Bete", types=["tl_rezept"])["treffer"]
    c = new(mcp, type="content", parent_id=a["id"], parent_type="tl_rezept", fields={"type": "text", "text": "<p>Tipp</p>"})
    assert sql(f"SELECT ptable FROM tl_content WHERE id={c['id']}") == "tl_rezept"
    mcp.approve("update_item", type="tl_rezept", id=a["id"], version=mcp("get_item", type="tl_rezept", id=a["id"])["version"], fields={"portionen": "6"})
    assert len(mcp("list_versions", type="tl_rezept", id=a["id"])) >= 1
    mcp.approve("set_published", type="tl_rezept", id=a["id"], published=True)
    assert sql(f"SELECT versteckt FROM tl_rezept WHERE id={a['id']}") == "0"
    mcp.approve("set_published", type="tl_rezept", id=a["id"], published=False)
    _, r = mcp.approve("delete_item", type="tl_rezept", id=a["id"])
    mcp.approve("undelete", trash_id=r["papierkorb_id"])
    assert sql(f"SELECT COUNT(*) FROM tl_content WHERE id={c['id']}") == "1"


def test_extension_without_publishing_needs_approval(mcp):
    n = sql("SELECT COUNT(*) FROM tl_rezept_zutat")
    p = mcp("create_item", type="tl_rezept_zutat", fields={"name": "Salz"})
    assert p["status"].startswith("VORSCHAU") and sql("SELECT COUNT(*) FROM tl_rezept_zutat") == n
    mcp("create_item", type="tl_rezept_zutat", fields={"name": "Salz"}, approval_code=p["approval_code"])
    assert int(sql("SELECT COUNT(*) FROM tl_rezept_zutat")) == int(n) + 1


def test_extension_permission_callback_applies(editor, mcp):
    sql("INSERT IGNORE INTO tl_rezept_zutat (id,tstamp,name) VALUES (1,1,'Salz'); INSERT IGNORE INTO tl_rezept_sammlung (id,tstamp,title,published) VALUES (1,1,'Erlaubt',1); INSERT IGNORE INTO tl_rezept_sammlung (id,tstamp,title,published) VALUES (900,1,'Verboten',1)")
    ids = [e["id"] for e in editor("list_items", type="tl_rezept_sammlung")["eintraege"]]
    assert 900 not in ids and 1 in ids
    editor.fail("get_item", type="tl_rezept_sammlung", id=900)
    sql("INSERT IGNORE INTO tl_rezept (id,pid,tstamp,sorting,name) VALUES (900,900,1,128,'Verbotenes Rezept')")
    editor.fail("get_item", type="tl_rezept", id=900)
    assert "Verbotenes" not in str(editor("search", query="Verbotenes", types=["tl_rezept"]))
    editor.fail("create_item", type="tl_rezept", parent_id=900, fields={"name": "x"})
    assert "nicht sehen" in editor.fail("get_item", type="tl_rezept_zutat", id=1) and editor("list_items", type="tl_rezept_zutat")["eintraege"] == []


def test_content_follows_rights_of_extension_parent(editor, mcp):
    sql("INSERT IGNORE INTO tl_rezept_sammlung (id,tstamp,title,published) VALUES (1,1,'Erlaubt',1),(900,1,'Verboten',1);"
        "INSERT IGNORE INTO tl_rezept (id,pid,tstamp,sorting,name) VALUES (900,900,1,128,'Verbotenes Rezept'),(901,1,1,128,'Erlaubtes Rezept');"
        "INSERT IGNORE INTO tl_content (id,pid,ptable,tstamp,sorting,type,text) VALUES (9000,900,'tl_rezept',1,128,'text','<p>Quittenprobe</p>'),(9001,901,'tl_rezept',1,128,'text','<p>Quittenprobe</p>'),(9002,1,'tl_geheim',1,128,'text','<p>Quittenprobe</p>')")
    find = lambda m: sorted(e["id"] for e in m("search", query="Quittenprobe", types=["content"])["treffer"])
    assert 9001 in find(editor) and not {9000, 9002} & set(find(editor)) and {9000, 9001} <= set(find(mcp)) and 9002 not in find(mcp), "nicht freigegebene Tabelle gilt auch für Administratoren"
    for i in (9000, 9002):
        editor.fail("get_item", type="content", id=i)
        editor.fail("update_item", type="content", id=i, version="x", fields={"text": "x"})
    mcp.fail("get_item", type="content", id=9002)
    assert editor("get_item", type="content", id=9001)["id"] == 9001


def test_write_right_cannot_change_visibility(editor, mcp, pages):
    """Ohne das Recht „Veröffentlichen“ auch nicht auf Umwegen: Anzeigezeitraum und Umzug in einen sichtbaren Bereich."""
    row = sql(f"SELECT HEX(alexf) FROM tl_user_group WHERE id={editor.gid}")
    sql(f"UPDATE tl_user_group SET alexf='{ser(['tl_content::type', 'tl_content::text', 'tl_content::invisible', 'tl_content::start', 'tl_content::stop'])}' WHERE id={editor.gid}")
    try:
        c = pages["eigene"]["content"]
        v = editor("get_item", type="content", id=c)["version"]
        assert "Veröffentlichen" in editor.fail("update_item", type="content", id=c, version=v, fields={"stop": "2020-01-01 10:00"})
        # derselbe Umweg über eine alte Fassung
        mcp.approve("update_item", type="content", id=c, version=v, fields={"stop": "2020-01-01 10:00"})
        mcp.approve("update_item", type="content", id=c, version=mcp("get_item", type="content", id=c)["version"], fields={"stop": None})
        old = [x["version"] for x in mcp("list_versions", type="content", id=c)["versionen"] if not x["aktiv"]]
        assert "Veröffentlichen" in editor.fail("restore_version", type="content", id=c, restore=max(old))
        hidden = int(sql(f"INSERT INTO tl_article (pid,tstamp,sorting,title,alias,inColumn,published) VALUES ({pages['eigene']['page']},1,512,'Verdeckt','verdeckt{RUN}','main',0); SELECT LAST_INSERT_ID()"))
        e = int(sql(f"INSERT INTO tl_content (pid,ptable,tstamp,sorting,type,text,invisible) VALUES ({hidden},'tl_article',1,128,'text','<p>geheim</p>',0); SELECT LAST_INSERT_ID()"))
        assert "Veröffentlichen" in editor.fail("move_item", type="content", id=e, parent_id=pages["eigene"]["article"], parent_type="article")
        editor.approve("move_item", type="content", id=c, parent_id=pages["eigene"]["article"], parent_type="article", after_id=0)
    finally:
        sql(f"UPDATE tl_user_group SET alexf=UNHEX('{row}') WHERE id={editor.gid}")


def test_instructions_need_active_right(pages):
    name, gid = user(["connect"], modules=["page"], pagemounts=[pages["eigene"]["page"]])
    m = Mcp(connect(login(name))["access_token"])
    init = lambda: m.rpc("initialize", dict(protocolVersion="2025-06-18", capabilities={}, clientInfo=dict(name="t", version="1"))).text
    assert "Testverein" in init()
    sql(f"UPDATE tl_user_group SET claudemcp=NULL WHERE id={gid}")
    assert "Testverein schreibt" not in init()


# ------------------------------------------------------------ Listen filtern

def test_list_filters(mcp, editor):
    a = int(sql("INSERT INTO tl_news_archive (tstamp,title,jumpTo) VALUES (1,'Filter',1); SELECT LAST_INSERT_ID()"))
    ids = [new(mcp, type="news", parent_id=a, fields={"headline": h, "date": d, "time": "12:00"})["id"] for h, d in (("Alt", "2025-03-01"), ("Mitte", "2026-05-02"), ("Neu", "2026-11-03"))]
    show(mcp, ("news", ids[1]))
    q = lambda **k: [e["id"] for e in mcp("list_items", type="news", parent_id=a, **k)["eintraege"]]
    assert q(published=True) == [ids[1]] and q(published=False) == [ids[2], ids[0]]
    assert q(filter={"date": {"from": "2026-01-01", "to": "2026-05-02"}}) == [ids[1]]
    assert q(filter={"date": "2026-11-03"}) == [ids[2]]
    assert q(filter={"date": {"from": "2026-01-01"}}, sort="headline") == [ids[1], ids[2]] and q(sort="-headline") == [ids[2], ids[1], ids[0]]
    assert q(filter={"headline": "Alt"}) == [ids[0]] and q(filter={"headline": {"contains": "it"}}) == [ids[1]] and q(filter={"featured": False}) == [ids[2], ids[1], ids[0]]
    for bad in (dict(filter={"password": "x"}), dict(filter={"id=1 OR 1": "x"}), dict(sort="id; DROP"), dict(filter={"date": {"from": "gestern"}}), dict(filter={"headline": {"like": "x"}}), dict(filter={"headline": ["x"]})):
        mcp.fail("list_items", type="news", parent_id=a, **bad)
    mcp.fail("list_items", type="tl_rezept_sammlung", filter={"api_key": {"contains": "s"}})
    editor.fail("list_items", type="news", parent_id=a, published=True)
    assert 900 not in [e["id"] for e in editor("list_items", type="tl_rezept_sammlung", filter={"title": {"contains": "Verboten"}})["eintraege"]]


def test_revoke_endpoint(site):
    t = connect(login("tester"))
    m = requests.get(B + "/.well-known/oauth-authorization-server/claude-mcp").json()
    assert m["revocation_endpoint"] == RES + "/revoke"
    assert Mcp(t["access_token"]).rpc("ping").ok
    assert requests.post(RES + "/revoke", data={"token": "cmcp_rt_falsch"}).status_code == 200  # RFC 7009: verrät nichts
    assert requests.post(RES + "/revoke", data={"token": t["refresh_token"]}).status_code == 200
    assert Mcp(t["access_token"]).rpc("ping").status_code == 401


# ------------------------------------------------------------ FAQ und Newsletter

def test_faq(mcp):
    k = new(mcp, type="faq_category", fields={"title": "Allgemein", "headline": "Fragen"})
    f = new(mcp, type="faq", parent_id=k["id"], fields={"question": "Wann ist Probe?", "answer": "<p>Dienstags</p>"})
    assert f["veroeffentlicht"] is False
    show(mcp, ("faq", f["id"]))
    assert mcp("search", query="Dienstags")["treffer"][0]["id"] == f["id"]


def test_newsletter_without_addresses(mcp):
    sql("INSERT IGNORE INTO tl_newsletter_channel (id,tstamp,title) VALUES (5,1,'Rundbrief'); DELETE FROM tl_newsletter_recipients; INSERT INTO tl_newsletter_recipients (pid,tstamp,email,active) VALUES (5,1,'geheim@example.org',1),(5,1,'zwei@example.org',0)")
    ch = mcp("get_item", type="newsletter_channel", id=5)
    assert ch["abonnenten_aktiv"] == 1 and ch["abonnenten_inaktiv"] == 1 and "geheim@" not in str(ch)
    n = new(mcp, type="newsletter", parent_id=5, fields={"subject": "Januar", "content": "<p>Hallo</p>"})
    assert sql(f"SELECT sent FROM tl_newsletter WHERE id={n['id']}") in ("", "0")
    mcp.fail("update_item", type="newsletter", id=n["id"], version=n["version"], fields={"sent": True})
    mcp.fail("list_items", type="tl_newsletter_recipients")


# ------------------------------------------------------------ Verweise vor dem Löschen

def test_delete_names_references(mcp, site, pages):
    p = new(mcp, type="page", parent_id=site, fields={"title": "Verlinkt"})
    c = new(mcp, type="content", parent_id=pages["fremde"]["article"], parent_type="article", fields={"type": "text", "text": f"<p><a href=\"{{{{link_url::{p['id']}}}}}\">x</a></p>"})
    r = mcp("delete_item", type="page", id=p["id"])
    assert f"{c['id']}" in str(r["vorschau"]["achtung"]["stellen"])
    q = new(mcp, type="page", parent_id=site, fields={"title": "Nicht verlinkt"})
    assert "achtung" not in mcp("delete_item", type="page", id=q["id"])["vorschau"]


# ------------------------------------------------------------ Protokoll

def test_log(mcp, editor, pages):
    sql("DELETE FROM tl_claude_mcp_log")
    c = new(mcp, type="content", parent_id=pages["fremde"]["article"], parent_type="article", fields={"type": "text", "text": "<p>GEHEIMTEXT</p>"})
    mcp.approve("update_item", type="content", id=c["id"], version=c["version"], fields={"text": "<p>GEHEIMTEXT2</p>"})
    editor.fail("delete_item", type="content", id=c["id"])
    mcp("site_overview")
    rows = [r.split("\t") for r in sql("SELECT username,tool,target,status,details FROM tl_claude_mcp_log ORDER BY id").split("\n")]
    assert [r[1:4] for r in rows] == [["create_item", f"content in {pages['fremde']['article']}", "done"], ["update_item", f"content {c['id']}", "preview"], ["update_item", f"content {c['id']}", "done"], ["delete_item", f"content {c['id']}", "rejected"]]
    assert rows[0][0] == "tester" and rows[3][0] == editor.name and rows[1][4] == "text" and "GEHEIMTEXT" not in str(rows)


def test_log_module_is_read_only(browser, mcp):
    r = browser.get(B + "/contao?do=claude_mcp_log")
    assert r.status_code == 200 and "update_item" in r.text and not re.search(r"do=claude_mcp_log&amp;[^\"]*act=(delete|edit|create|copy)", r.text)


def test_editor_sees_only_own_log(editor, mcp):
    mcp.fail("delete_item", type="content", id=999999)
    editor.fail("delete_item", type="content", id=999998)
    sql(f"UPDATE tl_user_group SET modules='{ser(MODULES + ['claude_mcp_log'])}' WHERE id={editor.gid}")
    try:
        page = editor.s.get(B + "/contao?do=claude_mcp_log").text
        assert "content 999998" in page and "content 999999" not in page
        foreign = sql("SELECT id FROM tl_claude_mcp_log WHERE target='content 999999' LIMIT 1")
        r = editor.s.get(B + f"/contao?do=claude_mcp_log&act=show&id={foreign}")
        assert "999999" not in r.text
    finally:
        sql(f"UPDATE tl_user_group SET modules='{ser(MODULES)}' WHERE id={editor.gid}")


def test_log_cannot_inject_code(browser, editor):
    """Das Protokoll zeigt Administratoren, was ein Redakteur (oder ein getäuschtes Claude) geschickt hat."""
    x = "<img src=x onerror=alert(1)>"
    editor.fail("delete_item", type=x, id=1)
    editor.fail(x)
    editor.fail("create_folder", path="files/" + x)
    editor.fail("update_item", type="content", id=1, version="x", fields={x: 1})
    page = browser.get(B + "/contao?do=claude_mcp_log").text
    assert "onerror" in page and "<img src=x" not in page
    assert sql("SELECT COUNT(*) FROM tl_claude_mcp_log WHERE CONCAT(tool,target,details,client) LIKE '%<%'") == "0"
    for i in sql("SELECT id FROM tl_claude_mcp_log ORDER BY id DESC LIMIT 4").split():
        assert "<img src=x" not in browser.get(B + f"/contao?do=claude_mcp_log&act=show&id={i}").text


def test_test_key(browser, editor):
    r = post(browser, "testread")
    key = re.search(r"Bearer (cmcp_at_[\w-]+)", r.text).group(1)
    assert r.status_code == 200 and "no-store" in r.headers["Cache-Control"] and key not in browser.get(B + "/contao/claude-mcp").text
    assert sql("SELECT COUNT(*) FROM tl_claude_mcp WHERE client='test' AND expires>UNIX_TIMESTAMP()+7*86400") == "0"
    m = Mcp(key)
    assert m("site_overview") and all(t["annotations"]["readOnlyHint"] for t in tools(m).values())
    own = re.search(r"Bearer (cmcp_at_[\w-]+)", post(editor.s, "testwrite").text).group(1)
    m = Mcp(own)
    assert "update_item" in tools(m) and "set_published" not in tools(m)
    fam = sql("SELECT family FROM tl_claude_mcp WHERE client='test' ORDER BY id DESC LIMIT 1")
    assert fam in editor.s.get(B + "/contao/claude-mcp").text
    post(editor.s, fam)
    assert m.rpc("ping").status_code == 401


def test_old_entries_are_purged(browser):
    sql("INSERT INTO tl_claude_mcp_log (tstamp,username) VALUES (1,'uralt'); INSERT INTO tl_claude_mcp (tstamp,kind,hash,expires) VALUES (1,'at','abgelaufen',1)")
    sh("php vendor/bin/contao-console contao:cron 'AndiMb\\ContaoClaudeMcpBundle\\Cron\\PurgeCron' --force")
    assert sql("SELECT COUNT(*) FROM tl_claude_mcp_log WHERE username='uralt'") == "0" and sql("SELECT COUNT(*) FROM tl_claude_mcp WHERE hash='abgelaufen'") == "0"


# ------------------------------------------------------------ Backend

def post(s, action, **data):
    u = B + "/contao/claude-mcp"
    tok = html.unescape(re.search(r'name="REQUEST_TOKEN" value="([^"]*)"', s.get(u).text).group(1))
    return s.post(u, data=dict(REQUEST_TOKEN=tok, action=action, **data), allow_redirects=False)


def test_manage_page_of_editor(editor, mcp):
    page = editor.s.get(B + "/contao/claude-mcp")
    assert page.status_code == 200 and 'id="main_headline"' in page.text and "ctrl_instructions" not in page.text
    foreign = sql("SELECT t.family FROM tl_claude_mcp t JOIN tl_user u ON u.id=t.user WHERE u.username='tester' AND t.kind='rt' LIMIT 1")
    own = sql(f"SELECT t.family FROM tl_claude_mcp t JOIN tl_user u ON u.id=t.user WHERE u.username='{editor.name}' AND t.kind='rt' LIMIT 1")
    assert own in page.text and foreign not in page.text
    for action in ("off", "all", "instructions"):
        assert post(editor.s, action, instructions="x").status_code == 403
    post(editor.s, foreign)
    mcp("site_overview")  # fremde Verbindung bleibt


def test_instructions(browser, mcp):
    page = browser.get(B + "/contao/claude-mcp").text
    assert "tl_geheim" in page and "tl_rezept_zutat" not in page and "tl_user" not in page
    assert post(browser, "instructions", instructions="Probe <b>ist</b> dienstags").status_code == 303
    text = mcp.rpc("initialize", dict(protocolVersion="2025-06-18", capabilities={}, clientInfo=dict(name="t", version="1"))).json()["result"]["instructions"]
    assert "Testverein schreibt sich mit V" in text and "Probe <b>ist</b> dienstags" in text
    assert "Probe &lt;b&gt;ist" in browser.get(B + "/contao/claude-mcp").text
    post(browser, "instructions", instructions="")


def test_claude_button(browser, editor, pages):
    c = pages["eigene"]["content"]
    for s in (browser, editor.s):
        page = s.get(B + f"/contao?do=article&table=tl_content&id={c}&act=edit").text
        url = unquote(html.unescape(re.search(r'href="(https://claude\.ai/new\?q=[^"]+)"', page).group(1)))
        assert f"type content, id {c}" in url and "Zebratext" not in url
    r = browser.get(B + f"/preview.php/eigene{RUN}.html")
    r = r if r.ok else browser.get(B + f"/preview.php/eigene{RUN}")
    assert "claude-mcp-preview" in r.text and f"type page, id {pages['eigene']['page']}" in unquote(html.unescape(r.text))
    public = requests.get(r.url.replace("/preview.php", ""))
    assert public.ok and "claude" not in public.text.lower()


def test_permission_field_in_backend(browser, editor):
    r = browser.get(B + f"/contao?do=group&act=edit&id={editor.gid}")
    assert 'name="claudemcp[]"' in r.text and "Claude verbinden und Inhalte lesen" in r.text
