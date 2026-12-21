# Plans: how to find your way

An area is one problem; its roadmap lists the rows that solve it, with their status. A release board picks which rows of each area ship in that version: start there, `versions/<version>/<version>-release-board.md`.

| Folder | What |
|---|---|
| `versions/<version>/` | One release board: scope, owners, order, decisions. Deleted once the release ships (git keeps it) |
| `<area>/` | Related plans one owner plans ahead together. Its roadmap (or README) is the folder's index and the only place with status |
| `<area>/<slug>.md` | One plan: goal, approach, checkpoints |

Areas today: `v11` (workflow core for v1.1; retires when v1.1 ships), `workflow-core` (the engine after v1.1), `scheduling`, `connectors`, `segments`, `subscribers`, `mati`, `template-library` (ideas, steps, extensions, the public page), `ecosystem` (extension plans), `dev` (tooling, releases). Each roadmap is a list of rows; a row is a draft until its owner confirms it, and gets a plan when a release picks it.

Plan names: words, no numbers, so two people never pick the same one.
