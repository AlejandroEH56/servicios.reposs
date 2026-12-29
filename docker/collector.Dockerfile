FROM golang:1.26.12-alpine@sha256:4d2cf55d41880773be5cf6ad35fbdd53d3555d44e476a7892594482eac973bbe AS build
ENV CGO_ENABLED=0 GOTOOLCHAIN=local GOMAXPROCS=2 GOFLAGS=-p=2
WORKDIR /build
COPY docker/collector-builder.yaml ./builder.yaml
RUN go install go.opentelemetry.io/collector/cmd/builder@v0.165.0 \
    && builder --config builder.yaml \
    && go version -m /out/otelcol-contrib
FROM otel/opentelemetry-collector-contrib@sha256:fd328de2552466ad78385e1b1289c3f2402b1c45f265b252aab1955b42845ac1
COPY --from=build /out/otelcol-contrib /otelcol-contrib
