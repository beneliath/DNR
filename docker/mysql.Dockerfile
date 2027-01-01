FROM golang:1.27.5-alpine@sha256:8a75a689dd0c842764e6df05ff6d8a06fd2c2824f3668352f747bef28e6b39fa AS gosu
# Pin 1.20 with moby/sys/user 0.4.1 and rebuild with the supported Go toolchain.
RUN CGO_ENABLED=0 go install github.com/tianon/gosu@29b939aa5bd4dc588af765b8248f6e39150d2565

FROM mysql:8.4@sha256:24989179f58856db763f418010c1169fecc944e3ec1ea7e921572d83eb070f70
# Keep the server, mysql client and mysqldump; the unused shell bundles its own
# obsolete Python libraries. Patch the base OS before CI qualifies the digest.
RUN microdnf remove -y mysql-shell \
    && microdnf update -y \
    && microdnf clean all
COPY --from=gosu /go/bin/gosu /usr/local/bin/gosu
COPY docker/mysqld.my /usr/sbin/mysqld.my
COPY docker/component_keyring_file.cnf /usr/lib64/mysql/plugin/component_keyring_file.cnf
COPY docker/mysql-encryption.cnf /etc/mysql/conf.d/dnr-encryption.cnf
RUN install -d -m 0700 -o mysql -g mysql /var/lib/mysql-keyring
# Logical restore verification also needs a writable, isolated keyring.
VOLUME /var/lib/mysql-keyring
COPY --chmod=0755 docker/mysql-encryption-entrypoint.sh /usr/local/bin/dnr-mysql-entrypoint
ENTRYPOINT ["dnr-mysql-entrypoint"]
CMD ["mysqld"]
