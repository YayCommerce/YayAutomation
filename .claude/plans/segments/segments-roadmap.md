# Segments roadmap

Problem: store owners want to reach a group (VIP, at risk, new) instead of one customer at a time. Segments are built on core tags and the v1.1 data queries.

Mike owns, after the connector foundation. Status: `draft | todo | doing | done`.

| Row | What | Depends on | Status |
|---|---|---|---|
| SG1 | Segments: templates first ([segments-brainstorm.md](segments-brainstorm.md)), saved rules over tags and data queries; segment membership as data, and as a For each source | workflow-core 9 (tags), 4 (query layer) | todo |
| SG2 | Broadcasts: send to a segment once. Open: send ourselves, or sync segments to Mailchimp or Klaviyo | SG1 | todo |
| SG3 | Predictions from order history: lifetime value, churn risk, next order date; as data and as segment rules | SG1 | draft |

Templates waiting: segment broadcasts (VIP, at risk, new), VIP early access to a sale (with a YayPricing rule), predicted lifetime value, churn, next order (SG3).
