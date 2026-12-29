FROM golang:1.27.5-alpine@sha256:8a75a689dd0c842764e6df05ff6d8a06fd2c2824f3668352f747bef28e6b39fa AS gosu
RUN GOBIN=/out CGO_ENABLED=0 go install github.com/tianon/gosu@6456aaa0f3c854d199d0f037f068eb97515b7513
FROM mysql:26.7.0@sha256:9d48c42f8341068f199116dfccb919b607c99765b5c61e549a548a43033471a4 AS production
ARG SECURITY_REFRESH=2026-12-28
RUN test -n "$SECURITY_REFRESH" && microdnf --disablerepo=mysqlinnovation-server-minimal --disablerepo=mysql-tools-community update -y \
    && microdnf remove -y mysql-shell \
    && microdnf clean all \
    && mysqld --version | grep -E 'Ver 26\.7\.0 '
COPY --from=gosu /out/gosu /usr/local/bin/gosu
RUN gosu nobody true
