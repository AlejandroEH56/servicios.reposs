#!/bin/sh
set -eu

# Fail on a distribution update instead of downgrading a newer vendor release.
set -- libcrypto3 libssl3
if apk info -e openssl >/dev/null; then
    set -- "$@" openssl
fi
for package do
    apk info -e "$package=3.5.10-r0"
done
(
    cd /patched
    for package do
        printf './%s-3.5.10-r101.apk\n' "$package"
    done | xargs apk add --no-network --keys-dir /patched/keys
)
for package do
    apk info -e "$package=3.5.10-r101"
done
