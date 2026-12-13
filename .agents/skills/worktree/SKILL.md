---
name: worktree
description: How to make and remove a git worktree of this repository, with its own app and database. Use whenever work needs a worktree.
---

# Worktree

Make and remove worktrees with `bin/worktree`, run in the main checkout. Don't use `git worktree` directly.

- `bin/worktree add <topic>` makes `../najam-stanova-<topic>` on a new branch `<topic>` from `main`, with its own `vendor/` and its own Docker Compose project (container, port and `data` volume). It prints the path. A subagent works there with `location: {folder: "<path>"}`.
- In the worktree, `docker compose up --build --wait --detach` starts its app, and `docker compose port app 80` prints the port Docker picked. The main checkout keeps port 8000.
- `bin/worktree remove <topic>` removes the folder, the app's container, volume and image, and the branch if `main` contains it. It stops without deleting anything when the worktree has uncommitted changes.

`prototype/` exists only in the main checkout. Run `composer install` in a worktree after changing `composer.json` or `composer.lock`.
