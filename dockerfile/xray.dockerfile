ARG image
FROM golang:alpine AS build
# Keep the SHA-256 verified official executable as the default. Only the
# opt-in filter uses the additional build of the same upstream revision.
ARG xray_version
COPY scripts/release.sh /tmp/release.sh
RUN --mount=type=secret,id=github_token apk add --no-cache git jq curl ca-certificates \
    && case "$xray_version" in v[0-9]*) pick="tag:$xray_version" ;; *) pick=latest:v ;; esac \
    && sh /tmp/release.sh XTLS/Xray-core "$pick" Xray-linux-64.zip /tmp/xray.zip > /tmp/tag \
    && mkdir /out \
    && unzip /tmp/xray.zip xray -d /out \
    && chmod +x /out/xray
COPY dockerfile/bittorrent /bt
RUN sh /bt/build.sh "$(cat /tmp/tag)"

FROM $image
LABEL org.botlight.project=vpnbot
RUN apk upgrade --no-cache \
    && apk add --no-cache openssh openssl jq curl iptables \
    && mkdir /root/.ssh
COPY --from=build /out/xray /out/xray-bt /usr/bin/
COPY --from=build /out/source/ /usr/share/doc/xray-bt/
ENV ENV="/system/profile"
