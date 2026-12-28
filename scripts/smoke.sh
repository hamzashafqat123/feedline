#!/usr/bin/env bash
# Checks the promises through a running API. Usage: scripts/smoke.sh [base URL]
# Needs bash, curl and jq, and a worker must be running. CI runs it against the Docker stack.
set -euo pipefail

api="${1:-http://127.0.0.1:8304}/api"

send() { # method, path, body
  curl -fsS --max-time 60 -X "$1" "$api/$2" -H "Content-Type: application/json" ${3:+-d "$3"}
}
user() { send POST users "{\"name\": \"$1\"}" | jq .id; }
publish() { send POST posts "{\"author_id\": $1, \"body\": \"smoke test\"}" | jq .id; }
feed() { # user: all pages of five, as one line of ids
  local before="" page ids=""
  while :; do
    page=$(send GET "users/$1/feed?limit=5$before")
    ids+=" $(jq -r '[.items[].id] | join(" ")' <<< "$page")"
    [ "$(jq .next <<< "$page")" != null ] || break
    before="&before=$(jq .next <<< "$page")"
  done
  xargs <<< "$ids"
}
expect() { # description, expected, actual
  if [ "$2" != "$3" ]; then echo "FAILED: $1: expected '$2', got '$3'"; exit 1; fi
  echo "ok: $1"
}

ann=$(user Ann); bob=$(user Bob); reader=$(user Reader); late=$(user Late)
send PUT "users/$reader/following/$ann"
send PUT "users/$reader/following/$bob"

posts=()
for _ in $(seq 6); do posts+=("$(publish "$ann")" "$(publish "$bob")"); done
newest_first=$(printf '%s\n' "${posts[@]}" | sort -rn | xargs)
expect "a feed has every post once, newest first" "$newest_first" "$(feed "$reader")"

send PUT "users/$late/following/$ann"
send PUT "users/$late/following/$bob"
expect "somebody who follows later sees the same" "$newest_first" "$(feed "$late")"

for _ in $(seq 120); do
  [ "$(send GET "posts/${posts[11]}" | jq -r .delivery)" = pushed ] && break
  sleep 0.5
done
expect "the worker has pushed the last post" pushed "$(send GET "posts/${posts[11]}" | jq -r .delivery)"
expect "and the feed is the same as before" "$newest_first" "$(feed "$reader")"
expect "but stored now" stored "$(send GET "users/$reader/feed" | jq -r '.items[0].source')"

for _ in $(seq 5); do publish "$ann" > /dev/null & done
wait
expect "posts sent at the same moment are all there" 17 "$(feed "$reader" | wc -w | tr -d ' ')"

send DELETE "posts/${posts[0]}"
expect "a deleted post is gone" 0 "$(feed "$reader" | tr ' ' '\n' | grep -cx "${posts[0]}" || true)"
send DELETE "users/$reader/following/$ann"
expect "after an unfollow, only the other author is left" 6 "$(feed "$reader" | wc -w | tr -d ' ')"
