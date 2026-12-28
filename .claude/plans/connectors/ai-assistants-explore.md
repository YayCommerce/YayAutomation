# Plan: YayMatik for AI assistants, explore (CN23, `next`)

## Goal
Find out how Claude or another AI assistant could list a store's workflows, run one and read its runs, and whether that's worth building.

## Approach
- Read what WordPress offers today: the Abilities API, and the MCP adapter that exposes abilities to assistants. Check what WooCommerce registers, and what Yay plugins would add.
- A spike on `next`: three abilities (list workflows, start a workflow by hand for a customer or order, read the last runs), each checking the caller's capabilities.
- Try them from an MCP client against wp-env, with fake data only.
- The findings note covers what works, the permissions model, the risks (an assistant starting workflows that email customers), and how this fits Mati's server.

## Checkpoints
1. Spike and findings — Risk: 1 — abilities on wp-env, a findings note here under "Findings".

## Out of scope
- Shipping anything, a YayMatik-hosted MCP server, an assistant creating or editing workflows.

## Decisions
- Run workflows only by hand, never activate or edit them, in the spike. — confirmed (auto)

## Meta
- Target branch: explore/ai-assistants
- Base branch: next
