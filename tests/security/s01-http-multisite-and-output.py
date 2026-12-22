#!/usr/bin/env python3
"""HTTP checks for S01 multisite roles and output handling on isolated QA."""
import argparse
import importlib.util
import json
import os
from pathlib import Path
import secrets
import urllib.parse

spec = importlib.util.spec_from_file_location("matrix", Path(__file__).with_name("s01-http-authorization-matrix.py"))
m = importlib.util.module_from_spec(spec)
spec.loader.exec_module(m)

def main():
    p=argparse.ArgumentParser()
    p.add_argument("--container", required=True)
    p.add_argument("--fixture-id", required=True, type=int)
    p.add_argument("--output", required=True)
    p.add_argument("--multisite", action="store_true")
    a=p.parse_args()
    m.HTTP_CONTAINER=a.container
    m.HTTP_HELPER="/tmp/s01-http-authorization-helper.php"
    h=lambda payload: m.php_op(a.container,m.HTTP_HELPER,payload)
    results=[]
    auth=None
    snapshot=None
    old_csv=None
    def check(name, response, status, extra=True):
        results.append({"test":name,"status":response["status"],"expected_status":status,
                        "content_type":response.get("content_type"),"cache_control":response.get("cache_control"),
                        "body_sha256":response.get("body_sha256"),"error_text":response.get("error_text",""),"pass":response["status"]==status and bool(extra)})
    try:
        auth=h({"op":"bootstrap","suffix":secrets.token_hex(4),"fixture_id":a.fixture_id})
        snapshot=h({"op":"snapshot","fixture_id":a.fixture_id})
        admin=auth["users"]["administrator"]
        if a.multisite:
            setup=h({"op":"multisite_prepare","user_ids":auth["user_ids"],
                     "super_id":auth["users"]["editor"]["user_id"],"other_id":auth["users"]["subscriber"]["user_id"]})
            results.append({"test":"multisite.capabilities","pass":bool(setup["super"] and setup["other_admin"] and setup["other_denied_here"])})
            for role in ("administrator","editor"):
                user=auth["users"][role]
                for action in ("vacimg_queue_status","vacimg_migration_status","vacimg_migration_diagnostics"):
                    response=m.ajax("",action,user,user["nonces"]["queue"],{"attachment_id":a.fixture_id})
                    check(role+"."+action,response,200,response.get("json_success") is True)
            other=auth["users"]["subscriber"]
            before=h({"op":"snapshot","fixture_id":a.fixture_id})
            for action in ("vacimg_queue_status","vacimg_migration_status","vacimg_migration_diagnostics"):
                response=m.ajax("",action,other,other["nonces"]["queue"],{"attachment_id":a.fixture_id})
                check("other-site.denied."+action,response,403)
            response=m.attachment_action("","vacimg_generate_webp",a.fixture_id,other,other["nonces"]["vacimg_generate_webp"])
            check("other-site.denied.attachment",response,500)
            after=h({"op":"snapshot","fixture_id":a.fixture_id})
            results.append({"test":"other-site.denied.side-effects","pass":m.volatile_equal(before,after)})
            subpath=(setup["other_path"] or "/").rstrip("/")
            response=m.http_request("","POST",subpath+"/wp-admin/admin-ajax.php",
                [("action","vacimg_migration_status"),("nonce",other["nonces"]["queue"])],other,host=setup["other_host"])
            check("other-site.authorized.own-site-status",response,200,response.get("json_success") is True)
        else:
            response=m.http_request("","GET","/wp-admin/upload.php?"+urllib.parse.urlencode({
                "vacimg_notice":"webp_success","vacimg_message":"VIO_REFLECTED_MARKER <script>vio_s01_xss</script>"}),None,admin)
            check("reflected-xss.notice",response,200,not response["body_has_xss_payload"])
            old_csv=h({"op":"seed_csv","fixture_id":a.fixture_id})
            response=m.post_action("","vacimg_export_report",admin,admin["nonces"]["export"],method="GET")
            check("csv.formula-neutralized",response,200,response["body_has_csv_neutralized"] and response["content_type"].startswith("text/csv"))
    finally:
        if old_csv is not None:
            h({"op":"restore_csv","fixture_id":a.fixture_id,"old":old_csv})
        if auth:
            if a.multisite:
                h({"op":"multisite_cleanup","fixture_id":a.fixture_id,"original_owner":auth["original_owner"],
                   "user_ids":auth["user_ids"],"original_admins":auth["network_admins"],"options":snapshot["options"] if snapshot else {}})
            else:
                h({"op":"cleanup","fixture_id":a.fixture_id,"original_owner":auth["original_owner"],
                   "user_ids":auth["user_ids"],"options":snapshot["options"] if snapshot else {}})
    report={"container":a.container,"fixture_id":a.fixture_id,"results":results,"secrets_written":False}
    Path(a.output).write_text(json.dumps(report,indent=2)+"\n")
    print(json.dumps({"tests":len(results),"failed":[x["test"] for x in results if not x["pass"]]}))
    return int(any(not x["pass"] for x in results))
if __name__=="__main__":
    raise SystemExit(main())
