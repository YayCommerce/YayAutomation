# Ecosystem Foundation
Dev: tvhoang91

Core's side and the proof that products work together safely in a workflow (docs/extensions-roadmap.md, its Words apply). Six extensions are built as scaffolds in YayMatik first; the last row copies each to its product's repo, where the product team writes the real adapter.

- [x] prepare: roadmap and plans, every decision the plans need settled (D7, D10, D11, D16, D19, D20, D24, D25); no code; from here the lane runs unattended until Review #47
- [x] [api-names](../plans/ecosystem/api-names.md) #52
- [x] [extension-scaffolds](../plans/ecosystem/extension-scaffolds.md) #53
- [x] [email-stack](../plans/ecosystem/email-stack.md) #54
- [x] [yaymagic-editor](../plans/ecosystem/yaymagic-editor.md) #55
- [x] [value-stack](../plans/ecosystem/value-stack.md) #56
- [x] [extension-check](../plans/ecosystem/extension-check.md) #57
- [x] Review ecosystem foundation
- activation-missing-plugin: a workflow whose condition reads an inactive plugin's data is refused at activation with `missing_plugin` ("Activate YayPricing…"), not the rule's "Choose data for each rule"; plan first
- yaymagic-live-preview: the fake YayMagic editor shows the email as it would send while the design is unsaved, and lists unknown tags (D31); `validate` gets the step's variable paths, so Activate refuses a design with one (D32); the tag engine reads tags a rich-text editor mangled (D36); plan first
- [copy-scaffolds](../plans/ecosystem/copy-scaffolds.md)
