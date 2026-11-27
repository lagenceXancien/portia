# Images used by the CI only (C2-13, US-019). This file is never built: it
# exists so that Dependabot (ecosystem "docker", directory /docker/ci)
# proposes the updates of these images, which do not appear in any Dockerfile
# or Compose file otherwise. scripts/verify-supply-chain.mjs refuses a
# workflow whose image differs from the one pinned here, so an update
# proposed by Dependabot has to be reported in .github/workflows/ci.yml.
#
# One stage per image; the stage names are documentation only.
FROM koalaman/shellcheck:v0.10.0@sha256:2097951f02e735b613f4a34de20c40f937a6c8f18ecb170612c88c34517221fb AS shellcheck
FROM semgrep/semgrep:1.185.0@sha256:67518c174185a2043fdbed16c70631b79209499b3671178e7194379b48295a0d AS semgrep
FROM mysql:8.4.10@sha256:ef9038553b7ea407704f16770e407ffd32f5566f125d0d94f63ff736af1d43f8 AS mysql
FROM chrislusf/seaweedfs:4.54@sha256:4b42c212543a0acd4c0e675215ecdcaf62a186ef98def76c7e12701871222d15 AS storage
