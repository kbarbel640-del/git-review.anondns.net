#!/usr/bin/env python3
"""PR-Stand von GitHub holen und ans git-review-Dashboard schicken.

Laeuft spaeter auf Server01 (dort liegt das GitHub-Token), nicht auf dem
Webspace und nicht auf der internen Homeserver-Platte.
Aufruf: sync-prs.py <github-token-datei> <sync-token-datei>
"""
import json, sys, urllib.request

OWNER = "kbarbel640-del"
REPOS = ["GENESIS", "zeit", "spectra", "SayHiDashBoard_v3", "trading"]
DASHBOARD = "https://git-review.anondns.net/?action=import"

gh_token = open(sys.argv[1]).read().strip()
sync_token = open(sys.argv[2]).read().strip()

def gh(path):
    req = urllib.request.Request(
        "https://api.github.com" + path,
        headers={"Authorization": "Bearer " + gh_token,
                 "Accept": "application/vnd.github+json",
                 "User-Agent": "git-review-sync"})
    with urllib.request.urlopen(req, timeout=30) as r:
        return json.load(r)

prs = []
for repo in REPOS:
    for pr in gh(f"/repos/{OWNER}/{repo}/pulls?state=open&per_page=50"):
        latest = {}
        for rev in gh(f"/repos/{OWNER}/{repo}/pulls/{pr['number']}/reviews?per_page=100"):
            login = rev["user"]["login"]
            latest[login] = {"name": login, "state": rev["state"],
                             "commit": rev.get("commit_id", ""),
                             "fresh": rev.get("commit_id") == pr["head"]["sha"],
                             "at": rev.get("submitted_at", "")}
        prs.append({"repo": repo, "number": pr["number"], "title": pr["title"],
                    "url": pr["html_url"], "draft": pr["draft"],
                    "head_sha": pr["head"]["sha"], "head_ref": pr["head"]["ref"],
                    "base_ref": pr["base"]["ref"], "author": pr["user"]["login"],
                    "created_at": pr["created_at"], "updated_at": pr["updated_at"],
                    "reviewers": sorted(latest.values(), key=lambda x: x["name"])})

req = urllib.request.Request(
    DASHBOARD, data=json.dumps({"prs": prs}).encode(), method="POST",
    headers={"X-Sync-Token": sync_token,
             "Content-Type": "application/json", "User-Agent": "git-review-sync"})
with urllib.request.urlopen(req, timeout=30) as r:
    print(r.read().decode())
