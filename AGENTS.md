<!-- SPDX-FileCopyrightText: 2026 The DocUp contributors -->
<!-- SPDX-License-Identifier: Apache-2.0 -->

# DocUp, for AI agents

DocUp is a self-hosted documentation portal: Laravel, Inertia and Vue, MySQL and Valkey, run with Docker Compose. Find your task and read that file. You do not need the rest.

| Your task | Read |
|---|---|
| Install DocUp for somebody | [agents/install.md](agents/install.md) |
| Set up DNS, certificates or a proxy | [agents/dns-and-tls.md](agents/dns-and-tls.md) |
| Publish documentation to an installation | [agents/publish.md](agents/publish.md) |
| Change settings, back up, upgrade, invite people, or let their AI assistants read the documentation | [agents/operate.md](agents/operate.md) |
| Fix an installation that does not work | [agents/troubleshoot.md](agents/troubleshoot.md) |
| Write documentation, in any toolchain DocUp supports | [skills/README.md](skills/README.md) |
| Change DocUp's own code | [CONTRIBUTING.md](CONTRIBUTING.md), and the rest of this file |

## Change the code

- **Read `CONTRIBUTING.md` first.** Branch from `development`, sign off each commit (`git commit -s`), and open the pull request into `development`.
- **Run it for development** with `compose.dev.yaml`, as section 3 of `CONTRIBUTING.md` describes. Tests run in the `app` container.
- **Test what you touched:** `./vendor/bin/pest <file>` for PHP, `npx vitest run <file>` for Vue.
- **Check it:** `./vendor/bin/pint`, `./vendor/bin/phpstan analyse`, and `./vendor/bin/pest tests/Arch`, which holds the rules the design depends on.
- **`§` references** in comments cite a specification that is not in this repository. Treat each as the name of a requirement, and do not remove one.
- **Documentation is part of the change.** In the same pull request, update the guides for people (`docs/`, `README.md`) and the pages for agents (`agents/`, `skills/`, this file), or say in its description why they need no change. Ask whether an agent that installs or runs DocUp would know about it.
- **`agents/` and `skills/` are published on docup.co.uk.** Tests hold every command, option and setting in them to the application, so change them together. The website has its own copy: if your change makes it out of date, say so in the pull request.
- **Never lower a gate or skip a test** to make a change pass.
