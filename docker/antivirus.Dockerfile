FROM php:8.4.29-fpm-alpine@sha256:d17ceb771c11fd5d5afa8c5a520224a0dc21fa9ed86800e5d7d0b5dd53305a8f AS openssl-backport
RUN apk add --no-cache alpine-sdk perl linux-headers doas
ENV JOBS=2 MAKEFLAGS=-j2 HARNESS_JOBS=2
WORKDIR /build/openssl
COPY docker/openssl-APKBUILD ./APKBUILD
COPY docker/openssl-auxv.patch docker/openssl-7b8b76968ed0.patch docker/openssl-fips.post-install ./
RUN --mount=type=tmpfs,target=/root/.abuild --mount=type=bind,source=docker/build-openssl.sh,target=/build/run.sh sh /build/run.sh

FROM clamav/clamav@sha256:ebec5bc138401b36ae987caa1a3fa3c3b2a21ed3d51f0bfa5852825e663e67b0
ARG SECURITY_REFRESH=2027-01-01
RUN test -n "$SECURITY_REFRESH" && apk upgrade --no-cache && apk add --no-cache 'zlib>=1.4-r0' 'libcrypto3>=3.5.10-r0' 'libssl3>=3.5.10-r0'
RUN --mount=type=bind,from=openssl-backport,source=/patched,target=/patched \
    --mount=type=bind,source=docker/install-openssl.sh,target=/tmp/install-openssl.sh sh /tmp/install-openssl.sh
