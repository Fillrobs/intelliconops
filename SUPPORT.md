# Support

Use GitHub Discussions or issues only after a public release establishes the
selected support channel. Use the appropriate category:

- installation or startup failure;
- reproducible bug with exact commit and host details;
- feature request or roadmap question;
- security report through the private process in `SECURITY.md`.

Before filing a bug, reproduce it with no private configuration:

1. Use a fresh clone and the documented environment example.
2. Run `docker compose -f compose.dev.yaml config -q`.
3. Record the OS, architecture, Docker/Compose versions and relevant service
   health output.
4. Redact credentials and private hostnames.
