#!/usr/bin/env bash
# Called over the existing deployment connection. Only the constrained public key is managed.
set -euo pipefail
umask 077
operation=$1
revision=$2
app=$3
public=$4
[[ "$operation" == grant || "$operation" == revoke ]]
[[ "$public" =~ ^AAAAC3NzaC1lZDI1NTE5AAAAI[A-Za-z0-9+/]{43}$ ]]
key="ssh-ed25519 $public"
printf '%s\n' "$key" | ssh-keygen -lf - | grep -F '(ED25519)'

cd "$HOME/.ssh"
test "$HOME" = /opt/automatization-app
test ! -L "$HOME/.ssh"
test -O .
test -w .
exec 9>.vk19-monitoring.lock
flock -x 9
file=authorized_keys
test ! -L "$file"
if test -e "$file"; then
    test -f "$file" && test -O "$file" && test -w "$file" || exit 1
fi

helper=vk19-monitoring-read.py
entry="restrict,command=\"/usr/bin/python3 -I $HOME/.ssh/$helper\" $key vk19-local-monitoring"
tmp=$(mktemp -d .vk19-ssh.XXXXXX)
trap 'rm -f "$tmp/keylist" "$tmp/helper"; rmdir "$tmp"' EXIT

if test "$operation" = grant; then
    if test -e "$file" && grep -Fq "$public" "$file" && ! grep -Fxq "$entry" "$file"; then
        echo 'Key already present with other settings, refusing to change it' >&2
        exit 1
    fi
    if test -e "$file" && grep -q ' vk19-local-monitoring$' "$file" && ! grep -Fxq "$entry" "$file"; then
        echo 'Revoke the previous managed key first' >&2
        exit 1
    fi
    git -C "$app" show "$revision:monitoring/ssh/read.py" > "$tmp/helper"
    /usr/bin/python3 -I -c 'import sys; compile(sys.stdin.read(), "read.py", "exec")' < "$tmp/helper"
    mv -fT "$tmp/helper" "$helper"
    if ! test -f "$file" || ! grep -Fxq "$entry" "$file"; then
        if test -s "$file"; then
            cat "$file" > "$tmp/keylist"
            if test -n "$(tail -c 1 "$file")"; then printf '\n' >> "$tmp/keylist"; fi
        fi
        printf '%s\n' "$entry" >> "$tmp/keylist"
        mv -fT "$tmp/keylist" "$file"
    fi
    grep -Fxq "$entry" "$file"
    echo 'Read-only monitoring key installed'
elif test -f "$file" && grep -Fxq "$entry" "$file"; then
    awk -v target="$entry" '$0 != target' "$file" > "$tmp/keylist"
    mv -fT "$tmp/keylist" "$file"
    echo 'Monitoring key revoked for new connections'
fi
