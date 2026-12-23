# Tags and consent: what segments and broadcasts expect

For whoever plans workflow-core row 9 (tags-consent). Segments and broadcasts are built first, on order rules and today's unsubscribe (decision 11).

## Agreed keys (settle with Mike before planning)
- **A person:** a user id, or a guest's billing email lowercased. Segments and Get customers already key guests this way ([customers-and-segments.md](customers-and-segments.md)).
- **Tag field name** for rules: propose `customer.tags`, a list of tag names. Confirm or rename once; segments read it.

## The two seams
- **Tag rules:** the segment editor's data list has a Tags group that is hidden until tags-consent lands. Adding it means: the rule's data source for `customer.tags`, comparisons "has tag" and "doesn't have tag". Whoever lands second wires it.
- **Opt-in filter:** broadcasts and the Mailchimp step skip `UnsubscribeStore` today. With opt-in mode, they also need "has marketing consent" per channel (email). Broadcasts don't release before this exists.

## Out of scope here
- How tags are stored, set or shown, and consent capture: tags-consent's own plan.
