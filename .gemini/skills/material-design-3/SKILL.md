---
name: material-design-3
description: "Design and review Luna Frontier web UI using Material Design 3, existing CSS tokens, adaptive layout, accessible components and restrained Expressive motion. Use for SPOTLIGHT, cards, navigation, chips, FABs, colors, typography and UI audits."
---

# Material Design 3 for Luna Frontier (Web)

Read AGENT.MD and DESIGN.MD first. DESIGN.MD is the project-specific source of truth; this skill operationalizes it, not an override. Use Google Material 3 guidance as reference, not as authorization to redesign unrelated UI. Use semantic HTML, existing vanilla JS and CSS partials. Do not introduce Android/Compose APIs, frameworks or component libraries.

## Workflow

1. Locate affected templates, styles, scripts, states and role tokens; inspect computed styles rather than inventing token names.
2. Preserve brand orange and fixed header/footer colors. Separate category identity from article-derived accent and surface colors. Reuse existing primary/on-primary, surface/on-surface, container, outline and state roles. Preserve mandated white foregrounds on filled controls; if contrast fails, adjust the background tone or request approval for conflicting changes.
3. Reuse existing type scale, spacing, shape and elevation. Favor hierarchy and whitespace over decorative borders and shadows. Keep body text left-aligned and support long Japanese titles, URLs and text zoom.
4. Choose components by purpose: links navigate, buttons trigger actions, chips represent filters or metadata, tabs switch related views. Avoid nested controls. For SPOTLIGHT preserve a readable image-free layout when requested; do not introduce feature thumbnails without approval.
5. Provide explicit hover, focus-visible, pressed, selected and disabled states when applicable. Preserve keyboard access, focus order, accessible names and state announcements. Aim for 48×48 CSS px touch targets per DESIGN.MD. Verify WCAG 2.2 AA contrast (4.5:1 normal text, 3:1 large text and relevant non-text UI). Do not rely on color alone.
6. Use content-driven breakpoints. Verify narrow mobile, tablet and desktop including zoom, safe-area, admin bar, and long or empty content; avoid overflow.
7. Limit Expressive motion to meaningful state changes. Respect prefers-reduced-motion; never make content depend on animation or JS success. Avoid layout shifts and duplicate listeners.

## Verification and handoff

Follow AGENT.MD for builds and local testing. Check light/dark modes, keyboard, focus, contrast, touch targets, responsive layout, no-image fallback, reduced motion and failure states. Inspect actual screenshots and computed styles in Chromium, WebKit and Firefox where relevant. Cloud-only work must mark LocalWP/cybernode.local and production tests NOT RUN and supply a local handoff. Report file/line, observed issue, expected result and verification status. Static review alone does not demonstrate conformance.

## References

- Google Material 3: https://m3.material.io/
- Foundations: https://m3.material.io/foundations
- Components: https://m3.material.io/components
- WCAG 2.2: https://www.w3.org/TR/WCAG22/
- Project: DESIGN.MD, AGENT.MD, web-design-guidelines, webapp-testing (where installed).
