#!/usr/bin/env python3
"""Dispatch selected legacy gates one at a time and poll exact-SHA completion."""
from __future__ import annotations
import argparse, datetime as dt, fnmatch, hashlib, json, os, pathlib, sys, time, urllib.error, urllib.parse, urllib.request

API = "https://api.github.com"
TOKEN = os.environ.get("GITHUB_TOKEN") or os.environ.get("GH_TOKEN")
REPO = os.environ.get("GITHUB_REPOSITORY", "")
HEAD = os.environ.get("TARGET_SHA", "")
TARGET_BRANCH = os.environ.get("TARGET_BRANCH", "")
DISPATCH_BRANCH = os.environ.get("DISPATCH_BRANCH", "")
DISPATCH_REF_SHA = os.environ.get("DISPATCH_REF_SHA", "")
PR_NUMBER = os.environ.get("PR_NUMBER", "")
RUN_ID = os.environ.get("GITHUB_RUN_ID", "local")
POLL_SECONDS = int(os.environ.get("POLL_SECONDS", "20"))
TIMEOUT_SECONDS = int(os.environ.get("GATE_TIMEOUT_SECONDS", "10800"))

class ApiError(RuntimeError): pass

def api(method: str, path: str, payload=None):
    if not TOKEN: raise ApiError("GITHUB_TOKEN is required")
    data = json.dumps(payload).encode() if payload is not None else None
    req = urllib.request.Request(API + path, data=data, method=method, headers={
        "Accept":"application/vnd.github+json", "Authorization":f"Bearer {TOKEN}",
        "X-GitHub-Api-Version":"2022-11-28", "User-Agent":"arna-pr-validation-coordinator",
        **({"Content-Type":"application/json"} if data is not None else {})
    })
    try:
        with urllib.request.urlopen(req, timeout=60) as response:
            raw=response.read()
            return json.loads(raw) if raw else {}
    except urllib.error.HTTPError as exc:
        body=exc.read().decode(errors="replace")
        raise ApiError(f"{method} {path} returned HTTP {exc.code}: {body}") from exc

def iso_now():
    return dt.datetime.now(dt.timezone.utc).replace(microsecond=0).isoformat().replace("+00:00","Z")

def parse_time(value):
    return dt.datetime.fromisoformat(value.replace("Z","+00:00"))

def file_sha(path: str) -> str:
    import subprocess
    raw=subprocess.check_output(["git","show",f"{HEAD}:{path}"])
    return hashlib.sha256(raw).hexdigest()

def input_fingerprint(gate: dict) -> str:
    raw=json.dumps(sorted(set(gate.get("changed_files",[]))),separators=(",",":")).encode()
    return hashlib.sha256(raw).hexdigest()

def artifact_inventory(run_id: int):
    data=api("GET",f"/repos/{REPO}/actions/runs/{run_id}/artifacts?per_page=100")
    return [a for a in data.get("artifacts",[]) if not a.get("expired",False)]

def artifact_match(artifacts, patterns):
    return [a for a in artifacts if any(fnmatch.fnmatch(a.get("name",""),p) for p in patterns)]

def prior_evidence(workflow_file, gate_id, workflow_sha, fingerprint, cache):
    for item in cache:
        if (item.get("gate")==gate_id and item.get("workflow")==workflow_file and
            item.get("target_sha")==HEAD and item.get("workflow_definition_sha")==workflow_sha and
            item.get("input_fingerprint")==fingerprint and item.get("conclusion")=="success"):
            try:
                present=artifact_inventory(int(item["run_id"]))
            except Exception:
                continue
            ids={a["id"] for a in present}
            if item.get("artifact_ids") and all(int(i) in ids for i in item["artifact_ids"]):
                return item
    return None

def verify_pr_identity():
    if PR_NUMBER != "432":
        raise ApiError("This coordinator is restricted to PR #432; refusing to dispatch any other PR")
    pr=api("GET",f"/repos/{REPO}/pulls/{PR_NUMBER}")
    if pr.get("head",{}).get("sha")!=HEAD or pr.get("head",{}).get("ref")!=TARGET_BRANCH:
        raise ApiError("PR head SHA/branch does not match the requested coordinator target")
    if pr.get("base",{}).get("sha")!=os.environ.get("BASE_SHA",""):
        raise ApiError("PR base SHA does not match the requested coordinator base")

def wait_for_coordinator_slot(workflow_file):
    wid=workflow_id(workflow_file)
    while True:
        listing=api("GET",f"/repos/{REPO}/actions/workflows/{wid}/runs?event=workflow_dispatch&branch={urllib.parse.quote(DISPATCH_BRANCH)}&per_page=100")
        active=[r for r in listing.get("workflow_runs",[]) if HEAD in r.get("display_title","") and "PR #432" in r.get("display_title","") and r.get("status") in ("queued","in_progress")]
        active.sort(key=lambda r:(r.get("created_at",""),r.get("id",0)))
        if not active or active[0].get("id")==int(RUN_ID):
            return
        print(f"Waiting for earlier coordinator run {active[0].get('id')} on PR #432 exact SHA {HEAD}")
        time.sleep(POLL_SECONDS)

def load_prior_cache(workflow_file):
    # Read coordinator evidence manifests from prior runs on this same branch and SHA.
    found=[]
    wid=workflow_id(workflow_file)
    listing=api("GET",f"/repos/{REPO}/actions/workflows/{wid}/runs?event=workflow_dispatch&branch={urllib.parse.quote(DISPATCH_BRANCH)}&per_page=100")
    for run in listing.get("workflow_runs",[]):
        if run.get("id")==int(RUN_ID) or HEAD not in run.get("display_title",""):
            continue
        try:
            artifacts=artifact_inventory(int(run["id"]))
            candidates=[a for a in artifacts if a.get("name")==f"arna-pr-validation-evidence-{HEAD}"]
            for artifact in candidates:
                request=urllib.request.Request(artifact["archive_download_url"],headers={
                    "Accept":"application/vnd.github+json","Authorization":f"Bearer {TOKEN}",
                    "X-GitHub-Api-Version":"2022-11-28","User-Agent":"arna-pr-validation-coordinator"})
                with urllib.request.urlopen(request,timeout=60) as response:
                    archive=response.read()
                import zipfile,io
                with zipfile.ZipFile(io.BytesIO(archive)) as bundle:
                    for name in bundle.namelist():
                        if name.endswith("coordinator-evidence.json"):
                            data=json.loads(bundle.read(name))
                            found.extend(data.get("evidence",[]))
        except Exception as exc:
            print(f"Evidence cache ignored for prior coordinator run {run.get('id')}: {exc}",file=sys.stderr)
    return found

def preflight_dispatchability(plan, gate_map):
    missing=[]
    seen=set()
    for gate in plan.get("gates",[]):
        for spec in gate_map.get("gates",{}).get(gate["gate"],[]):
            path=spec["workflow"]
            if path in seen: continue
            seen.add(path)
            encoded=urllib.parse.quote(path,safe="/")
            try:
                payload=api("GET",f"/repos/{REPO}/contents/{encoded}?ref=main")
                import base64
                source=base64.b64decode(payload.get("content","")).decode(errors="replace")
                if "workflow_dispatch:" not in source:
                    missing.append(path)
            except Exception as exc:
                missing.append(f"{path} (unavailable: {exc})")
    if missing:
        raise ApiError("No gates dispatched: these workflows are not workflow_dispatch-enabled on the repository default branch: "+", ".join(missing))

def workflow_id(workflow_file):
    data=api("GET",f"/repos/{REPO}/actions/workflows/{urllib.parse.quote(pathlib.PurePosixPath(workflow_file).name,safe='')}")
    return int(data["id"])

def dispatch_and_poll(workflow_file, target_input_names, timeout, gate_id):
    wid=workflow_id(workflow_file)
    started=iso_now()
    inputs={name:HEAD for name in target_input_names if name=="target_sha"}
    if "base_sha" in target_input_names: inputs["base_sha"]=os.environ.get("BASE_SHA","")
    if "coordinator_run_id" in target_input_names: inputs["coordinator_run_id"]=str(RUN_ID)
    if "coordinator_gate_id" in target_input_names: inputs["coordinator_gate_id"]=gate_id
    api("POST",f"/repos/{REPO}/actions/workflows/{wid}/dispatches",{"ref":DISPATCH_BRANCH,"inputs":inputs})
    deadline=time.monotonic()+timeout
    run=None
    while time.monotonic()<deadline:
        listing=api("GET",f"/repos/{REPO}/actions/workflows/{wid}/runs?event=workflow_dispatch&branch={urllib.parse.quote(DISPATCH_BRANCH)}&per_page=100")
        candidates=[r for r in listing.get("workflow_runs",[])
                    if r.get("head_sha")==DISPATCH_REF_SHA and parse_time(r["created_at"])>=parse_time(started)]
        if candidates:
            candidates.sort(key=lambda r:(r["created_at"],r["id"]),reverse=True)
            run=candidates[0]
            if run.get("status")=="completed": return run
        time.sleep(POLL_SECONDS)
    if run: raise ApiError(f"Timed out waiting for {workflow_file}; run_id={run['id']} status={run['status']}")
    raise ApiError(f"Timed out waiting for dispatch of {workflow_file}; no exact-SHA run appeared")

def main():
    parser=argparse.ArgumentParser()
    parser.add_argument("--plan",default="validation-plan.json")
    parser.add_argument("--map",default=".github/ci/pr-validation-gates.json")
    parser.add_argument("--output",default="coordinator-evidence.json")
    parser.add_argument("--timeout",type=int,default=TIMEOUT_SECONDS)
    args=parser.parse_args()
    if not REPO or not HEAD or not TARGET_BRANCH or not DISPATCH_BRANCH or not DISPATCH_REF_SHA or not PR_NUMBER: raise SystemExit("GITHUB_REPOSITORY, TARGET_SHA, TARGET_BRANCH, DISPATCH_BRANCH, DISPATCH_REF_SHA and PR_NUMBER are required")
    import subprocess
    if subprocess.check_output(["git","rev-parse","HEAD"],text=True).strip()!=HEAD:
        raise SystemExit("Coordinator checkout does not equal TARGET_SHA")
    verify_pr_identity()
    wait_for_coordinator_slot(".github/workflows/arna-pr-validation-plan.yml")
    plan=json.loads(pathlib.Path(args.plan).read_text())
    gate_map=json.loads(pathlib.Path(args.map).read_text())
    if plan.get("head_sha")!=HEAD: raise SystemExit("Plan head SHA does not match TARGET_SHA")
    preflight_dispatchability(plan,gate_map)
    cache=load_prior_cache(".github/workflows/arna-pr-validation-plan.yml")
    evidence=[]
    failures=[]
    for gate in sorted(plan.get("gates",[]),key=lambda x:(x.get("order",0),x.get("gate",""))):
        gate_id=gate["gate"]
        specs=gate_map.get("gates",{}).get(gate_id)
        if not specs: failures.append(f"{gate_id}: no gate-map entry"); break
        for spec in specs:
            workflow=spec["workflow"]
            try:
                wsha=file_sha(workflow)
                fingerprint=input_fingerprint(gate)
                reused=prior_evidence(workflow,gate_id,wsha,fingerprint,cache)
                if reused:
                    record=dict(reused); record["reused"]=True
                    evidence.append(record); print(f"REUSE {gate_id}: {workflow} run {record['run_id']}")
                    continue
                inputs=spec.get("inputs",["target_sha"])
                run=dispatch_and_poll(workflow,inputs,args.timeout,gate_id)
                artifacts=artifact_match(artifact_inventory(int(run["id"])),spec.get("evidence",[]))
                record={"gate":gate_id,"workflow":workflow,"target_sha":HEAD,
                        "workflow_definition_sha":wsha,"input_fingerprint":fingerprint,
                        "run_id":int(run["id"]),"conclusion":run.get("conclusion"),
                        "artifact_ids":[int(a["id"]) for a in artifacts],
                        "artifact_names":[a["name"] for a in artifacts],"reused":False}
                evidence.append(record)
                print(f"{run.get('conclusion','unknown').upper()} {gate_id}: {workflow} run {run['id']} artifacts={len(artifacts)}")
                if run.get("conclusion")!="success":
                    failures.append(f"{gate_id}: {workflow} concluded {run.get('conclusion')}")
                    break
                if not artifacts:
                    failures.append(f"{gate_id}: {workflow} passed but produced no recognized evidence artifact")
                    break
            except Exception as exc:
                failures.append(f"{gate_id}: {workflow}: {exc}")
                break
        if failures: break
    result={"schema_version":1,"target_sha":HEAD,"base_sha":plan.get("base_sha"),
            "coordinator_run_id":str(RUN_ID),"target_branch":TARGET_BRANCH,"dispatch_branch":DISPATCH_BRANCH,"dispatch_ref_sha":DISPATCH_REF_SHA,"evidence":evidence,
            "status":"failure" if failures else "success","failures":failures}
    pathlib.Path(args.output).write_text(json.dumps(result,indent=2)+"\n")
    print(json.dumps(result,indent=2))
    return 1 if failures else 0

if __name__=="__main__":
    sys.exit(main())
