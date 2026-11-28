# Security Policy

## Reporting a vulnerability

Please report security vulnerabilities responsibly using **GitHub private
vulnerability reporting**:

1. Go to the **Security** tab of this repository.
2. Select **Report a vulnerability**.
3. Provide a description, impact and reproduction steps.

Please do **not** open public issues for security problems.

## What to include

- Version of PocketMine-Fenix affected
- Description of the vulnerability and its impact
- Steps to reproduce or a proof of concept

We will acknowledge reports as soon as possible and coordinate a fix and
disclosure timeline with you.

## Supported versions

Only the latest published release receives security fixes.

## Updates and release authenticity

`updatepm` and the background download only trust GitHub: the file must come over verified HTTPS from
GitHub's release hosts and match the SHA-256 digest that GitHub publishes for the release asset. That
protects against tampering on the network, broken or partial downloads and files that are not a
PocketMine-Fenix release. It does **not** protect against someone who can publish releases in this
repository (a compromised maintainer account or token), nor against GitHub itself. The phar's own
SHA-1 checksum only detects damage; it is not a signature. Releases are not signed with a project key.
