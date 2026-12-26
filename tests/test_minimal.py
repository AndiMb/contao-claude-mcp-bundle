"""Das Bundle ohne News-, Kalender- und andere Erweiterungen (start.sh minimal)."""
import os, sys
sys.path.insert(0, os.path.dirname(__file__))
from test_mcp import Mcp, browser, connect, sql


def test_core_only(browser):
    sql("INSERT INTO tl_page (pid,tstamp,sorting,title,alias,type,language,fallback,published,dns,urlPrefix,useSSL) VALUES (0,1,128,'Start','start','root','de',1,1,'','',0)")
    root = int(sql("SELECT id FROM tl_page WHERE pid=0"))
    m = Mcp(connect(browser)["access_token"])
    # Ohne Seitenlayout legt Contao wie im Backend keinen Artikel an
    assert "enthaelt" not in m("create_item", type="page", parent_id=root, fields={"title": "Ohne Layout"})["angelegt"]
    sql("DELETE FROM tl_page WHERE pid>0; INSERT INTO tl_theme (tstamp,name) VALUES (1,'T'); INSERT INTO tl_layout (pid,tstamp,name,modules) VALUES (1,1,'L','a:1:{i:0;a:3:{s:3:\"mod\";s:1:\"0\";s:3:\"col\";s:4:\"main\";s:6:\"enable\";s:1:\"1\";}}'); UPDATE tl_page SET includeLayout=1, layout=1")
    o = m("site_overview")
    assert o["nachrichtenarchive"] == o["kalender"] == [] and "news" not in o["typen"] and "event" not in o["typen"]
    tools = {t["name"]: t for t in m.rpc("tools/list").json()["result"]["tools"]}
    assert "news" not in tools["create_item"]["inputSchema"]["properties"]["type"]["enum"]
    p = m("create_item", type="page", parent_id=root, fields={"title": "Neu"})["angelegt"]
    a = p["enthaelt"]["article"][0]["id"]
    c = m("create_item", type="content", parent_id=a, parent_type="article", fields={"type": "text", "text": "<p>Hallo</p>"})["angelegt"]
    m.approve("update_item", type="content", id=c["id"], version=c["version"], fields={"text": "<p>Neu</p>"})
    m.approve("apply_changes", changes=[dict(action="set_published", type=t, id=i, published=True) for t, i in (("content", c["id"]), ("article", a), ("page", p["id"]))])
    r = m("check_site")
    assert r["fehler"] == {} and r["geprueft"] == {"artikel": 1, "seiten": 2, "inhaltselemente": 1}
    m.approve("set_published", type="page", id=p["id"], published=False)
    assert m("search", query="Neu")["treffer"]
    m.fail("list_items", type="news", parent_id=1)
    assert m("get_item", type="page", id=p["id"])["veroeffentlicht"] is False


def test_contao_manager_accepts_package():
    """Der Contao Manager vergleicht nur require mit der kleinsten Version der Installation (5.7.* => 5.7.0)."""
    import json
    with open(os.path.join(os.path.dirname(__file__), "..", "composer.json"), encoding="utf8") as f:
        c = json.load(f)
    assert c["require"]["contao/core-bundle"] == "5.3.* || 5.7.*" and c["conflict"]["contao/core-bundle"] == "<5.3.56 || >=5.4 <5.7.19"
