# Images used by the CI only (C2-13, US-019). This file is never built: it
# exists so that Dependabot (ecosystem "docker", directory /docker/ci)
# proposes the updates of these images, which do not appear in any Dockerfile
# or Compose file otherwise. scripts/verify-supply-chain.mjs refuses a
# workflow whose image differs from the one pinned here, so an update
# proposed by Dependabot has to be reported in .github/workflows/ci.yml.
#
# One stage per image; the stage names are documentation only.
FROM koalaman/shellcheck:v0.10.0@sha256:2097951f02e735b613f4a34de20c40f937a6c8f18ecb170612c88c34517221fb AS shellcheck
FROM semgrep/semgrep:1.172.0@sha256:65dcd4408adda7c183a6b4550cb1e9b19f7f627a6fbb7e0559bd466bedc44d7b AS semgrep
FROM mysql:8.4.10@sha256:ef9038553b7ea407704f16770e407ffd32f5566f125d0d94f63ff736af1d43f8 AS mysql
FROM chrislusf/seaweedfs:4.52@sha256:57877e32bb90073b37dc109b438ba66e84fd5ed9ced5f5c04f56444ef243ce59 AS storage
