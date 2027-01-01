FROM clamav/clamav@sha256:ebec5bc138401b36ae987caa1a3fa3c3b2a21ed3d51f0bfa5852825e663e67b0
ARG SECURITY_REFRESH=2026-12-28
RUN test -n "$SECURITY_REFRESH" && apk upgrade --no-cache && apk add --no-cache 'zlib>=1.4-r0' 'libcrypto3>=3.5.10-r0' 'libssl3>=3.5.10-r0'
