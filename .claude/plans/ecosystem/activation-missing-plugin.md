# Plan: Activation refuses a condition on an inactive plugin's data

## Goal
A workflow whose condition reads an inactive plugin's data is refused at Activate / Update with `missing_plugin` ("This workflow uses YayPricing, which isn't active. …"), not the rule's "Choose data for each rule."

## Approach
- **PHP.** `Validator::errors()` asks `Criteria::inactive_plugin()` for each condition node: a plugin found raises `missing_plugin` on the node, and `step_error` skips that node, as for an inactive step.
- **Health check.** `HealthCheck::missing_plugin()` also lists active workflows with such a condition (they run and skip it).
- **Editor.** Meta gains `inactivePlugins` (off module id → label, from the step index; YayPricing has no steps, so `inactiveSteps` can't carry it). `validation.ts` mirrors the PHP check, with a parity test. `./run.sh meta-fixture`.

## Checkpoints
1. Validator, Health check, editor mirror — Risk: 2 — PHPUnit for Validator and Health check, Vitest for `validation.ts`; on wp-env with YayPricing's scaffold off, Activate on a workflow with a YayPricing rule shows `missing_plugin`.

## Out of Scope
- The rule picker's display of a field whose plugin is off.
- The run-time skip (built in value-stack, V4).

## Decisions
- P1.1 Health check `missing_plugin` also counts active workflows whose condition reads an inactive plugin's data — confirmed
- Amends value-stack V4: activation now refuses such a workflow with `missing_plugin`, not the rule's settings error — confirmed (lane row)
- P1.2 A merge tag on an inactive plugin's data keeps "unknown variable" (pre-existing); naming the plugin is later work — confirmed

## Meta
- Target branch: review/a-1
- Base branch: develop
