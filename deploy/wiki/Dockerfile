# syntax=docker/dockerfile:1

FROM python:3.12-slim AS docs
ARG WIKI_DOCS_COMMIT=unrecorded-build-input
WORKDIR /build

COPY requirements-docs.txt ./
RUN python -m pip install --no-cache-dir --requirement requirements-docs.txt

COPY mkdocs.yml THIRD_PARTY_NOTICES.md ./
COPY IntelliconOpsDOCS ./IntelliconOpsDOCS
COPY scripts/build_wiki.py ./scripts/build_wiki.py
COPY wiki/public-files.json ./wiki/public-files.json
RUN python scripts/build_wiki.py \
    --docs-commit "${WIKI_DOCS_COMMIT}" \
    --site-dir /output/site

FROM nginx:1.29-alpine
ARG WIKI_DOCS_VERSION=1.0.0-rc.1

COPY deploy/wiki/nginx.conf.template /tmp/default.conf.template
COPY --from=docs /output/site /usr/share/nginx/html/${WIKI_DOCS_VERSION}

RUN sed "s|__WIKI_DOCS_VERSION__|${WIKI_DOCS_VERSION}|g" /tmp/default.conf.template > /etc/nginx/conf.d/default.conf && \
    rm /tmp/default.conf.template && \
    sed -i '/^user /d; s#/run/nginx.pid#/tmp/nginx.pid#; s#/var/run/nginx.pid#/tmp/nginx.pid#' /etc/nginx/nginx.conf && \
    chown -R nginx:nginx /var/cache/nginx /var/log/nginx /usr/share/nginx/html /etc/nginx/conf.d

EXPOSE 8080
HEALTHCHECK --interval=10s --timeout=5s --retries=12 \
    CMD wget -q -O /dev/null http://127.0.0.1:8080/healthz || exit 1

USER nginx
