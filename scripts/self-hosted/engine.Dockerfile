# artfct-engine: stores and serves artifacts (backend-server).
# Build from the repository root:
#   docker build -f scripts/self-hosted/engine.Dockerfile -t artfct-engine .
FROM rust:1-alpine AS build
RUN apk add --no-cache musl-dev
RUN --mount=type=cache,target=/usr/local/cargo/registry cargo install --locked cargo-auditable --version 0.7.8
WORKDIR /src
COPY . .
RUN --mount=type=cache,target=/usr/local/cargo/registry --mount=type=cache,target=/src/target \
    cargo auditable build --release --locked -p artfct-server && cp target/release/artfct-server /artfct-server

FROM gcr.io/distroless/static-debian13:nonroot
COPY --from=build /artfct-server /artfct-server
COPY --from=build /src/THIRD_PARTY_NOTICES.md /usr/share/doc/artfct-engine/THIRD_PARTY_NOTICES.md
ENV ARTFCT_BIND_ADDR=0.0.0.0:8080
EXPOSE 8080
ENTRYPOINT ["/artfct-server"]
