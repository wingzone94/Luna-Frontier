# Skill sources and sync

Canonical: .agents/skills/. Shared skills mirror to .gemini/skills/. webapp-testing remains agent-only. Run bash scripts/check-skills-sync.sh after changes.

## WordPress Agent Skills (vendored)

Source: https://github.com/WordPress/agent-skills/tree/2410a9f553542c213f1605db8e02e70acae8e43a/skills
Pinned upstream commit: 2410a9f553542c213f1605db8e02e70acae8e43a
License: GPL-2.0-or-later, WordPress Contributors. See third-party/wordpress-agent-skills-NOTICE.txt and third-party/GPL-2.0.txt. Vendored files (including Gemini copies) retain their upstream license; repository MIT licensing does not replace it.

- wordpress-router
- wp-project-triage
- wp-wpcli-and-ops
- wp-plugin-development
- wp-rest-api
- wp-block-development

Local modifications: adapt repository-relative skill paths; add Luna-specific guardrails to router and WP-CLI. Upstream scripts and references otherwise retained. Router may suggest uninstalled skills; do not auto-install them. Upstream targets WordPress 7.0+; verify actual supported versions. The existing skills-lock.json remains unchanged because these are manually vendored rather than installed by the skills CLI. Update by reviewing the pinned source and license, preserving local guardrails, syncing both trees and running the checker.

## material-design-3

Original Luna Frontier Web skill, based on DESIGN.MD and links to Google Material 3 and WCAG. No third-party skill text imported. MIT (repository license).
