ARG image
FROM golang:alpine AS go
# a fixed release; the Go checksum database (sum.golang.org) verifies the
# module and all its dependencies during the download
ARG dnstt_version=v1.20260501.0
RUN echo "$dnstt_version" > /tmp/botlight-version \
    && CGO_ENABLED=0 go install -trimpath -ldflags="-s -w" \
    www.bamsoftware.com/git/dnstt.git/dnstt-server@$dnstt_version
FROM $image
LABEL org.botlight.project=vpnbot
COPY --from=go /tmp/botlight-version /etc/botlight-version
COPY --from=go /go/bin/dnstt-server /usr/local/bin/
# vpnbot: the shared tunnel account; a fixed uid for the iptables owner
# rules in start_dnstt.sh
# security updates of the base image's packages (ca-certificates, openssl, ...)
# on every build, not only what the base image was pulled with
RUN apk upgrade --no-cache \
    && apk add --no-cache openssh iptables \
    && mkdir -p /root/.ssh \
    && adduser -D -u 10001 -s /bin/sh vpnbot
ENV ENV="/system/profile"
