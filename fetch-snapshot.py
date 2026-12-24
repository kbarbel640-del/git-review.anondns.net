import json, subprocess, sys
REPOS = ["GENESIS", "zeit", "spectra", "SayHiDashBoard_v3", "trading"]
OWNER = "kbarbel640-del"
def call(name, args):
    out = subprocess.run(["/opt/hatch/bin/github", "call-read-tool", "--name", name,
                          "--arguments-json", json.dumps(args)],
                         capture_output=True, text=True, timeout=120)
    data = json.loads(out.stdout)
    text = data["result"]["content"][0]["text"]
    return json.loads(text)

def reviewers(repo, pr):
    try:
        revs = call("pull_request_read", {"owner": OWNER, "repo": repo,
                    "pullNumber": pr["number"], "method": "get_reviews"})
    except Exception:
        return []
    latest = {}
    for r in revs:
        login = r.get("user", {}).get("login", "?")
        latest[login] = {"name": login, "state": r.get("state", ""),
                         "commit": r.get("commit_id", ""),
                         "fresh": r.get("commit_id", "") == pr.get("head", {}).get("sha", ""),
                         "at": r.get("submitted_at", "")}
    return sorted(latest.values(), key=lambda x: x["name"])

prs = []
for repo in REPOS:
    try:
        items = call("list_pull_requests", {"owner": OWNER, "repo": repo, "state": "open", "perPage": 50})
    except Exception as e:
        print(repo, "FEHLER", e, file=sys.stderr); continue
    for pr in items:
        prs.append({
            "repo": repo, "number": pr["number"], "title": pr["title"],
            "url": pr.get("html_url", f"https://github.com/{OWNER}/{repo}/pull/{pr['number']}"),
            "draft": bool(pr.get("draft")), "head_sha": pr.get("head", {}).get("sha", ""),
            "head_ref": pr.get("head", {}).get("ref", ""), "base_ref": pr.get("base", {}).get("ref", ""),
            "author": pr.get("user", {}).get("login", ""),
            "created_at": pr.get("created_at", ""), "updated_at": pr.get("updated_at", ""),
            "reviewers": reviewers(repo, pr),
        })
    print(repo, len(items))
json.dump({"prs": prs}, open(sys.argv[1], "w"), ensure_ascii=False, indent=1)
print("gesamt", len(prs))
