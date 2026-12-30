ARG image
FROM $image
# makefile: superseded builds are pruned by this label
LABEL org.botlight.project=vpnbot
# ocserv builds with meson since 1.4; release tarball pinned and checked
# against the sha512 from the Alpine aports recipe (testing/ocserv)
ARG ocserv_version=1.6.1
ARG ocserv_sha512=1dafe01f18159b890e8dd5f24a5d3637702c26457eca3900e71ae391f665976b63cee60c6141dabcfc3b5f7991c600ce7b769b2a897bb2ad207c6e8e70c8e774
COPY dockerfile/ocserv-redirect.patch /tmp/ocserv-redirect.patch
# security updates of the base image's packages (ca-certificates, openssl, ...)
# on every build, not only what the base image was pulled with
# The headers (-dev) are for the build only: the image keeps the libraries
# ocserv and occtl are linked against (found by scanelf; its list is split
# into package names on purpose).
# Keep the CVE-2026-151236 fix even on local builds without Trivy.
# hadolint ignore=SC2046
RUN apk upgrade --no-cache \
    && apk add --no-cache openssh 'talloc>=2.6.0-r0' \
    iptables \
    && apk add --no-cache --virtual .build-deps \
    build-base \
    linux-headers \
    meson \
    patch \
    gperf \
    protobuf-c-compiler \
    xz \
    libtasn1-progs \
    pax-utils \
    gnutls-dev \
    libev-dev \
    linux-pam-dev \
    lz4-dev \
    libseccomp-dev \
    libnl3-dev \
    readline-dev \
    libtasn1-dev \
    talloc-dev \
    protobuf-c-dev \
    llhttp-dev \
    && cd /tmp \
    && archive="ocserv-${ocserv_version}.tar.xz" \
    && (wget -T 30 -O "$archive" "https://www.infradead.org/ocserv/download/$archive" \
        || wget -T 30 -O "$archive" "https://distfiles.alpinelinux.org/distfiles/edge/$archive") \
    && echo "${ocserv_sha512}  $archive" | sha512sum -c - \
    && tar -xf "$archive" \
    && cd ocserv-${ocserv_version} \
    && patch -p1 --fuzz=0 < /tmp/ocserv-redirect.patch \
    && meson setup build --prefix=/usr --buildtype=release \
    && ninja -C build \
    && ninja -C build install \
    && echo "${ocserv_version}+botlight.2" > /etc/botlight-version \
    && cd / \
    && rm -rf /tmp/ocserv-* \
    && apk add --no-cache --virtual .ocserv-run $(scanelf --needed --nobanner --format '%n#p' /usr/sbin/ocserv* /usr/bin/occtl /usr/bin/ocpasswd \
        | tr ',' '\n' | sort -u | sed 's/^/so:/') \
    && apk del .build-deps \
    && mkdir /root/.ssh
