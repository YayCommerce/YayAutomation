# Plans: how to find your way

An area is one problem; its roadmap lists the rows that solve it, with their status. A release board picks which rows of each area ship in that version: start there, `versions/<version>/<version>-release-board.md`.

| Folder | What |
|---|---|
| `versions/<version>/` | One release board: scope, owners, order, decisions. Deleted once the release ships (git keeps it) |
| `<area>/` | Related plans one owner plans ahead together. Its roadmap (or README) is the folder's index and the only place with status |
| `<area>/<slug>.md` | One plan: goal, approach, checkpoints |

Areas today: `v11` (workflow core for v1.1; retires when v1.1 ships), `template-library` (ideas, steps, extensions, the public page), `ecosystem` (extension plans), `mati`, `dev` (tooling, releases). `scheduling`, `connectors`, `segments`: each a roadmap of rows, plans added as rows are picked.

Plan names: words, no numbers, so two people never pick the same one.
