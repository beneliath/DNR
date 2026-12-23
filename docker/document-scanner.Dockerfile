FROM clamav/clamav:stable_base@sha256:ee425afd8686954aa1cb6588d92d38ede7b26323e8a1c16b4a9fa1d05032463a

# Pick up Alpine security fixes published since the upstream ClamAV build.
RUN apk upgrade --no-cache
