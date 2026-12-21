# Plans: how to find your way

Start from the release board: `versions/<version>/<version>-release-board.md` says what the release includes, who owns each part and in which order, and links each area's roadmap. The area roadmap holds the plans and their status.

| Folder | What |
|---|---|
| `versions/<version>/` | One release board: scope, owners, order, decisions. Deleted once the release ships (git keeps it) |
| `<area>/` | Related plans one owner plans ahead together. Its roadmap (or README) is the folder's index and the only place with status |
| `<area>/<slug>.md` | One plan: goal, approach, checkpoints |

Areas today: `v11` (workflow core for v1.1; retires when v1.1 ships), `template-library` (ideas, steps, extensions, the public page), `ecosystem` (extension plans), `mati`, `dev` (tooling, releases). New work opens its area when its first plan is saved: scheduling, connectors, segments.

Plan names: words, no numbers, so two people never pick the same one.
