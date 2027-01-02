#!/bin/sh
set -eu

printf '%s\n' 'permit nopass root as root' > /etc/doas.conf
abuild-keygen -a -i -n
if ! abuild -F -r -P /out > /build/openssl-check.log 2>&1; then
    tail -n 100 /build/openssl-check.log
    exit 1
fi
tail -n 35 /build/openssl-check.log
grep -F 'All tests successful.' /build/openssl-check.log
mkdir -p /patched/keys
cp /root/.abuild/*.pub /patched/keys/
for package in libcrypto3 libssl3 openssl; do
    cp /out/*/*/"$package-3.5.10-r101.apk" /patched/
done
apk --keys-dir /patched/keys verify /patched/*.apk
