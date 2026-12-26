#!/usr/bin/env bash
set -euo pipefail

target=${STORYTELLER_SSH_TARGET:-kyosserver@kyosserver.sakura.ne.jp}
app=${STORYTELLER_REMOTE_APP:-/home/kyosserver/storyteller}
public=${STORYTELLER_REMOTE_PUBLIC:-/home/kyosserver/www/storyteller}
port=${STORYTELLER_SSH_PORT:-22}
php=${STORYTELLER_REMOTE_PHP:-php}
source="$(dirname "$(realpath "$0")")"

if [[ ! $target =~ ^[A-Za-z0-9_][A-Za-z0-9_-]*@[A-Za-z0-9][A-Za-z0-9.-]*$ ||
      ! $port =~ ^[0-9]{1,5}$ || ! $php =~ ^(php|(/[A-Za-z0-9_.-]+)+)$ ]]; then
    echo 'Invalid SSH target, port or PHP executable.' >&2
    exit 1
fi
for path in "$app" "$public"; do
    if [[ ! $path =~ ^(/[A-Za-z0-9_.-]+)+$ || $path =~ /[.]{1,2}(/|$) ]]; then
        echo 'Invalid absolute deployment path.' >&2
        exit 1
    fi
done
if [[ $app == "$public" || $app == "$public/"* || $public == "$app/"* ]]; then
    echo 'Private and public paths must not overlap.' >&2
    exit 1
fi

ssh=(ssh -p "$port" -o BatchMode=yes -o StrictHostKeyChecking=yes)
sync=(rsync -rt -e "ssh -p $port -o BatchMode=yes -o StrictHostKeyChecking=yes")
sha=$(git -C "$source" rev-parse --verify HEAD)
if [[ ! $sha =~ ^[0-9a-f]{40}$ ]]; then
    echo 'Could not determine the local Git commit.' >&2
    exit 1
fi
stage=$(mktemp -d)
trap 'rm -rf -- "$stage"' EXIT
git -C "$source" archive "$sha" app bin/storyteller.php public/index.php public/style.css public/app.js | tar -x -C "$stage"

remote_stage=$("${ssh[@]}" "$target" \
    "umask 077 && mkdir -p '$app/releases' '$app/storage' '$public' && chmod 700 '$app/releases' '$app/storage' && chmod 755 '$public' && mktemp -d '$app/releases/.deploy.XXXXXX'")
if [[ $remote_stage != "$app/releases/.deploy."* || ! ${remote_stage#"$app/releases/.deploy."} =~ ^[A-Za-z0-9]+$ ]]; then
    echo 'Invalid remote staging directory.' >&2
    exit 1
fi
"${sync[@]}" --chmod=D700,F600 "$stage/app" "$stage/bin" "$target:$remote_stage/"
"${ssh[@]}" "$target" "mkdir -p '$remote_stage/public'"
"${sync[@]}" --chmod=F600 "$stage/public/style.css" "$stage/public/app.js" "$target:$remote_stage/public/"
"${ssh[@]}" "$target" "'$php' '$remote_stage/bin/storyteller.php' activate '$sha' && rm -rf '$remote_stage'"
printf "<?php\nreturn '%s';\n" "$app" | "${ssh[@]}" "$target" \
    "tmp=\$(mktemp '$public/.bootstrap-path.XXXXXX') && cat > \"\$tmp\" && chmod 644 \"\$tmp\" && mv -f \"\$tmp\" '$public/bootstrap-path.php'"
"${sync[@]}" --chmod=F644 "$stage/public/index.php" "$target:$public/"
echo "Upload finished: $public ($sha)"
