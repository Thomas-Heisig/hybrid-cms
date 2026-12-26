#!/usr/bin/env python3
"""Synthetic neutral public APIs, search, taxonomy and metadata through real readers."""
import importlib.util
import json
from pathlib import Path
import tempfile
import time

ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location("common",ROOT/"tests/canonical-public-query-common.py")
q=importlib.util.module_from_spec(spec);spec.loader.exec_module(q)
routes={
 "search":"/suche.php?q=Fixture%20public","topic_search":"/suche.php?topic=fixture-topic",
 "topics":"/topics.php","topic":"/topics.php?slug=fixture-topic",
 "collection":"/structured.php","library":"/structured.php?type=chapter",
 "chronology":"/chronologie.php","home":"/index.php"
}
with tempfile.TemporaryDirectory(prefix="canonical-query-") as work:
    tmp=Path(work); clock=int(time.time()); file=tmp/"native.json";native=tmp/"native"
    env=q.setup(native,"sqlite",clock,False)
    q.cli(native,env,["tests/canonical-public-query-fixture.php","native",file])
    with q.serve(native,env,False) as base:
        expected={endpoint:q.api_rows(base,endpoint) for endpoint in ("/content-api-v1.php","/structured-content-v1.php")}
        q.check(len(expected["/content-api-v1.php"])==1 and len(expected["/structured-content-v1.php"])==2,"synthetic public counts")
        topic=q.api_rows(base,"/structured-content-v1.php",{"topic":"fixture-topic"})
        q.check(len(topic)==1,"topic relation missing")
        pages={k:q.page_summary(base,v) for k,v in routes.items()}; sitemap=q.sitemap(base)
    q.check(pages["search"]["search_results"],"native search fixture empty")
    for driver in ("json","sqlite"):
        site=tmp/driver;env=q.setup(site,driver,clock,True)
        q.cli(site,env,["tests/canonical-public-query-fixture.php","canonical",file])
        state=site/"var"/"canonical-isolated"/("editorial."+driver);before=q.digest(state)
        with q.serve(site,env,True) as base:
            q.security_probe(base)
            for endpoint,rows in expected.items():
                actual=q.api_rows(base,endpoint,canonical=True)
                q.check(actual==rows,"synthetic full API parity")
                for id,item in rows.items():
                    status,body,_=q.request(base,endpoint+"?id="+id)
                    actual_item=json.loads(body).get("item")
                    if "relations" in actual_item: actual_item["relations"]=sorted(actual_item["relations"],key=lambda x:(x["type"],x["target_id"]))
                    q.check(status==200 and actual_item==item,"API item parity")
            q.check(q.request(base,"/content-api-v1.php?id=2")[0]==404,"hidden classic API")
            q.check(q.request(base,"/structured-content-v1.php?id=3")[0]==404,"hidden structured API")
            q.check(q.api_rows(base,"/structured-content-v1.php",{"topic":"fixture-topic"},True)==topic,"topic filter parity")
            q.check(q.sitemap(base,True)==sitemap,"synthetic sitemap parity")
            result={k:q.page_summary(base,v,True) for k,v in routes.items()}
            for k,actual in result.items():
                native_page=pages[k]
                q.check(actual["status"]==native_page["status"]==200 and not actual["error"],"actual reader route failed: "+k)
                for field in ("heading","main_links","navigation","search_results","metadata"):
                    q.check(actual[field]==native_page[field],"synthetic reader difference: "+k+" "+field)
        q.check(q.digest(state)==before,"public readers altered canonical state")
        print(json.dumps({"driver":driver,"public_api_ids":3,"actual_routes":len(routes),
                          "topic_filter":True,"sitemap":True,"private_denials":True,"cutover_allowed":False}))
