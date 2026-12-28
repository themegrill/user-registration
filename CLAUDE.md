@AGENTS.md

Claude Code slash commands in `.claude/skills/` are pointers. Follow the `.agents/skills/` file they name. Do not copy rules into this file.

Project subagents in `.claude/agents/` (`urm-code-reviewer`, `urm-ecosystem-tracer`, `urm-qa-engineer`, `urm-devil-advocate`) run those skills in isolated fresh contexts for cold reviews, cross-addon tracing, isolated QA, and pre-verdict red-team challenges.
