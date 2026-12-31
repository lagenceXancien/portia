# Images used by the CI only (C2-13, US-019). This file is never built: it
# exists so that Dependabot (ecosystem "docker", directory /docker/ci)
# proposes the updates of these images, which do not appear in any Dockerfile
# or Compose file otherwise. scripts/verify-supply-chain.mjs refuses a
# workflow whose image differs from the one pinned here, so an update
# proposed by Dependabot has to be reported in .github/workflows/ci.yml.
#
# One stage per image; the stage names are documentation only.
FROM koalaman/shellcheck:v0.11.0@sha256:61862eba1fcf09a484ebcc6feea46f1782532571a34ed51fedf90dd25f925a8d AS shellcheck
FROM semgrep/semgrep:1.185.0@sha256:67518c174185a2043fdbed16c70631b79209499b3671178e7194379b48295a0d AS semgrep
FROM mysql:26.10.0.1@sha256:9092489f49fb59c4ba6c1425c6a59f71f864f24bf4339a5a26b718adc7a8b343 AS mysql
FROM chrislusf/seaweedfs:4.54@sha256:4b42c212543a0acd4c0e675215ecdcaf62a186ef98def76c7e12701871222d15 AS storage
