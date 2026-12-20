#!/usr/bin/env python3
"""Recheck the exact synthetic legacy URL after migration, including proxy cache headers."""
import argparse
import hashlib
import http.client
import json
from pathlib import Path
p=argparse.ArgumentParser()
p.add_argument("--probe",required=True)
p.add_argument("--output",required=True)
a=p.parse_args()
probe=json.loads(Path(a.probe).read_text())
rows=[]
for port in (8184,8190):
    c=http.client.HTTPConnection("127.0.0.1",port,timeout=20)
    c.request("GET",probe["legacy_url"],headers={"Host":"localhost:"+str(port),"Connection":"close"})
    r=c.getresponse()
    body=r.read()
    digest=hashlib.sha256(body).hexdigest()
    rows.append({"lane":"apache" if port==8184 else "nginx","status":r.status,
                 "content_type":r.getheader("Content-Type"),"content_length":r.getheader("Content-Length"),
                 "cache_control":r.getheader("Cache-Control"),"cache_status":r.getheader("X-Cache-Status"),
                 "bytes":len(body),"sha256":digest,"contains_protected_bytes":digest==probe["legacy_sha256"]})
    c.close()
Path(a.output).write_text(json.dumps(rows,indent=2)+"\n")
print(json.dumps(rows))
