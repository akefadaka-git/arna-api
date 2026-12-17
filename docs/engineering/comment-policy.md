# Source comment standard

## 01. Purpose
Keep source comments concise, useful, and consistent across ARNA API and App.

## 02. Required style
- Use numbered headers such as `// 01. Resolve tenant context.` for meaningful logical sections.
- Keep explanatory comments to one to three short lines.
- Explain intent, constraints, security boundaries, or non-obvious business rules.
- Remove repeated, obsolete, speculative, and self-evident comments.
- Remove commented-out code; use version control for history.
- Prefer clear names and small functions over explanatory prose.

## 03. Preserve essential documentation
Retain API contracts, PHPDoc/type annotations, security rationale, legal and statutory rules, migration warnings, generated-code notices, licenses, and tool directives when they are required for correctness or compliance. Do not delete comments that carry machine-readable metadata.

## 04. Pull request gate
The comment-policy workflow checks newly added source comments. It rejects long prose blocks and comment lines over 140 characters. Numbered section headers and recognized tooling directives are allowed. Reviewers must still inspect changed code for unnecessary comments and commented-out implementation.

## 05. Safe cleanup
Do not change runtime behavior, public contracts, authorization, tenant isolation, data handling, or business calculations as part of comment-only cleanup. Separate functional optimization from comment-only edits and run the relevant regression suite for every behavior change.
