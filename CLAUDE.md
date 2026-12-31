@AGENTS.md

Claude Code slash commands in `.claude/skills/` are pointers. Follow the `.agents/skills/` file they name. Do not copy rules into this file.

The parent session is the single GitHub writer. It resolves scope and holds, claims the card when authorized, launches isolated workers and publishes only after verifying their evidence. A bare agent name plus URL requests read-only analysis.

For issue implementation use `urm-developer`. Use the shared GitHub workflow in AGENTS.md. Coordinate fresh checks yourself when a worker cannot delegate. Keep the reviewer read-only and publish only authorized results from the parent session.

Other project subagents in `.claude/agents/` (`urm-code-reviewer`, `urm-ecosystem-tracer`, `urm-qa-engineer`, `urm-devil-advocate`) run those skills in isolated fresh contexts for cold reviews, cross-addon tracing, isolated QA, and pre-verdict red-team challenges.
