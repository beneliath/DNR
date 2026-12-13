FROM clamav/clamav:stable_base@sha256:548d1393f9623108e24867107d0efe13ff29b9bff6a2a52efe7d9541f8d10a2b

# Pick up Alpine security fixes published since the upstream ClamAV build.
RUN apk upgrade --no-cache
