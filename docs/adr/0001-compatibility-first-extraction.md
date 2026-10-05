# ADR 0001: Compatibility-first extraction

- Status: Accepted
- Date: 2026-09-21

## Context

The initial implementation already processes real WooCommerce order state and persists payment/invoice/transaction data under Spatial Flow-specific identifiers. The project is being separated into a standalone codebase with the long-term goal of becoming platform-neutral payment infrastructure.

## Decision

The first standalone repository imports V0.3.0 without renaming persistence/runtime identifiers. New architecture is introduced outside-in, beginning with tests and pure verification boundaries. Compatibility facades remain until versioned migrations exist.

## Consequences

Positive:

- Existing behavior is easier to compare and roll back.
- Historical orders remain interpretable.
- Core extraction can be reviewed in small changes.
- Git history can show meaningful architectural evolution rather than one destructive rename.

Negative:

- Spatial Flow/Project 2 naming remains visible temporarily.
- The first repository version is not yet a clean generic API.
- Some duplicated legacy/new paths remain until later milestones.
