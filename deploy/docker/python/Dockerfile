ARG OPENSSH_VERSION=10.6p2

FROM python:3.12-slim AS openssh-client

ARG OPENSSH_VERSION
ARG OPENSSH_SHA256_BASE64=muRIcgkM8vBrPPn/FH5/FvMJZxNAdj7S+ZJIOYrinVs=

RUN apt-get update && \
    apt-get install -y --no-install-recommends ca-certificates curl build-essential libssl-dev libz-dev && \
    curl --proto '=https' --tlsv1.2 -fsSLo /tmp/openssh.tar.gz \
        "https://cdn.openbsd.org/pub/OpenBSD/OpenSSH/portable/openssh-${OPENSSH_VERSION}.tar.gz" && \
    openssh_sha256_hex="$(printf '%s' "${OPENSSH_SHA256_BASE64}" | base64 -d | od -An -tx1 | tr -d ' \n')" && \
    echo "${openssh_sha256_hex}  /tmp/openssh.tar.gz" | sha256sum -c - && \
    tar -xzf /tmp/openssh.tar.gz -C /tmp

WORKDIR /tmp/openssh-${OPENSSH_VERSION}
RUN ./configure --prefix=/usr/local --sysconfdir=/etc/ssh && \
    make -j"$(nproc)" && \
    make install

FROM python:3.12-slim

ARG OPEN_TOFU_VERSION=1.13.12
ARG TARGETARCH=amd64
ARG OPEN_TOFU_SHA256_AMD64=8b3aaaedb04ee0744419d9af85b19f86f7c2e9573c1624bb6cadd3d7ed4634db
ARG OPEN_TOFU_SHA256_ARM64=b7e63253f186194c3b6f3a394dc6b80ee3eda728d65014997cc38cec9d40f6cc

ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1
ENV INTELLICONOPS_IAC_ROOT=/var/lib/intelliconops/iac \
    INTELLICONOPS_IAC_MODULE_ROOT=/workspace/iac/modules \
    TF_PLUGIN_CACHE_DIR=/var/cache/intelliconops/tofu/plugins \
    HOME=/home/intelliconops
WORKDIR /workspace/worker

# Install Azure CLI, AWS CLI, and Google Cloud CLI
RUN apt-get update && \
    apt-get install -y --no-install-recommends curl gnupg ca-certificates iproute2 wireguard-tools unzip apt-transport-https lsb-release libssl3t64 zlib1g && \
    curl -sL https://aka.ms/InstallAzureCLIDeb | bash && \
    curl "https://awscli.amazonaws.com/awscli-exe-linux-x86_64.zip" -o /tmp/awscliv2.zip && \
    unzip -q /tmp/awscliv2.zip -d /tmp && \
    /tmp/aws/install && \
    rm -rf /tmp/aws /tmp/awscliv2.zip && \
    curl -fsSL https://packages.cloud.google.com/apt/doc/apt-key.gpg | gpg --dearmor -o /usr/share/keyrings/cloud.google.gpg && \
    echo "deb [signed-by=/usr/share/keyrings/cloud.google.gpg] https://packages.cloud.google.com/apt cloud-sdk main" > /etc/apt/sources.list.d/google-cloud-sdk.list && \
    apt-get update && apt-get install -y --no-install-recommends google-cloud-cli

# Required by the per-request IAM Roles Anywhere profile used for AWS CLI calls.
RUN ARCH=$(uname -m | sed 's/x86_64/X86_64/;s/aarch64/Aarch64/') \
    && curl -fsSL "https://rolesanywhere.amazonaws.com/releases/1.8.4/${ARCH}/Linux/Amzn2023/aws_signing_helper" -o /usr/local/bin/aws_signing_helper \
    && chmod 0755 /usr/local/bin/aws_signing_helper

# Install a pinned OpenTofu release and verify it against the published SHA-256.
RUN set -eux; \
    case "${TARGETARCH}" in \
        amd64) tofu_sha256="${OPEN_TOFU_SHA256_AMD64}" ;; \
        arm64) tofu_sha256="${OPEN_TOFU_SHA256_ARM64}" ;; \
        *) echo "Unsupported OpenTofu architecture: ${TARGETARCH}" >&2; exit 1 ;; \
    esac; \
    tofu_archive="tofu_${OPEN_TOFU_VERSION}_linux_${TARGETARCH}.zip"; \
    curl --proto '=https' --tlsv1.2 -fsSLo "/tmp/${tofu_archive}" \
        "https://github.com/opentofu/opentofu/releases/download/v${OPEN_TOFU_VERSION}/${tofu_archive}"; \
    echo "${tofu_sha256}  /tmp/${tofu_archive}" | sha256sum -c -; \
    unzip -q "/tmp/${tofu_archive}" -d /usr/local/bin tofu; \
    chmod 0755 /usr/local/bin/tofu; \
    rm -f "/tmp/${tofu_archive}"; \
    install -d -m 0700 /var/lib/intelliconops/iac /var/cache/intelliconops/tofu/plugins; \
    tofu version; \
    apt-get purge -y curl gnupg gnupg-l10n dirmngr gpg gpg-agent gpgconf gpgsm apt-transport-https lsb-release unzip; \
    apt-get autoremove -y; \
    apt-get clean; \
    rm -rf /var/lib/apt/lists/*

COPY worker/requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt
COPY automation/ansible/collections/requirements.yml /tmp/ansible-collections.yml
RUN ansible-galaxy collection install -r /tmp/ansible-collections.yml -p /workspace/ansible/repos/collections && \
    find /workspace/ansible/repos/collections -type d -name tests -prune -exec rm -rf {} + && \
    rm -rf /usr/local/lib/python3.12/site-packages/ansible/galaxy/data/apb \
        /usr/lib/google-cloud-sdk/platform/ext-runtime \
    && rm /tmp/ansible-collections.yml
COPY worker/intelliconops_worker ./intelliconops_worker
COPY automation/opentofu/modules /workspace/iac/modules
COPY automation/ansible /workspace/ansible
COPY --from=openssh-client /usr/local/bin/ssh /usr/local/bin/ssh
COPY --from=openssh-client /usr/local/bin/scp /usr/local/bin/scp
COPY --from=openssh-client /usr/local/bin/sftp /usr/local/bin/sftp
COPY --from=openssh-client /usr/local/bin/ssh-keygen /usr/local/bin/ssh-keygen
COPY --from=openssh-client /usr/local/bin/ssh-keyscan /usr/local/bin/ssh-keyscan
COPY --from=openssh-client /usr/local/libexec/ /usr/local/libexec/
COPY --from=openssh-client /tmp/openssh-10.6p2/LICENCE /usr/share/doc/openssh/LICENCE
RUN useradd --system --uid 1000 --create-home --home-dir /home/intelliconops --shell /usr/sbin/nologin intelliconops && \
    install -d -o intelliconops -g intelliconops -m 0700 /home/intelliconops && \
    chown -R intelliconops:intelliconops /home/intelliconops && \
    install -d -o intelliconops -g intelliconops -m 0700 /workspace/ssh /etc/wireguard /var/lib/intelliconops/iac && \
    install -d -o intelliconops -g intelliconops -m 0700 /var/cache/intelliconops/tofu/plugins

USER intelliconops

HEALTHCHECK --interval=10s --timeout=5s --retries=12 \
    CMD python -c 'import json,urllib.request; data=json.load(urllib.request.urlopen("http://127.0.0.1:8000/health")); assert data["status"] == "ok"' || exit 1

CMD ["uvicorn", "intelliconops_worker.main:app", "--host", "0.0.0.0", "--port", "8000"]
