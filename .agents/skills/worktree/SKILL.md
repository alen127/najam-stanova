---
name: worktree
description: A git worktree of this repository with its own app and database, for an agent that works in parallel with others. Use to start a task in a worktree, and to finish or remove one.
---

# Worktree

A worktree is the folder `../najam-stanova-<topic>` on the branch `<topic>`, made from `main`. It has its own `vendor/` and its own Docker Compose project, named after the folder. So the worktree's app gets its own container, its own port and its own `data` volume with the SQLite databases. The main checkout keeps port 8000. `prototype/` exists only in the main checkout.

## Make a worktree

1. Run `bin/worktree add <topic>` in the main checkout. `<topic>` is a short kebab-case name of the task, and it is also the branch name. The command prints the worktree's path.
2. Work in that path. To give the worktree to a subagent, spawn it with `location: {folder: "<path>"}`.
3. Start the app in the worktree: `docker compose up --build --wait --detach`. The command returns when the app answers, in about 5 s when Docker has the image layers in its cache.
4. Get the app's port: `docker compose port app 80`. Docker picks a free port, and the port changes when the container is recreated.

`bin/worktree add` copies `vendor/` from the main checkout instead of running `composer install`. Run `composer install` in the worktree after you change `composer.json` or `composer.lock`.

## Work in the worktree

- Run every command (`bin/console`, `composer`, `docker compose`, `git`) in the worktree's folder.
- To see a code change in the app, run `docker compose up --build --wait --detach` again. In a terminal, `docker compose watch --no-up` syncs each saved file instead.
- Commit on the branch `<topic>`. The pre-commit hook formats PHP, as in the main checkout.
- `composer check` must pass before you finish.

## Finish the work

Work lands on `main` without pull requests. When `composer check` passes in the worktree:

1. Rebase the branch on the current `main` (`git fetch origin && git rebase origin/main`) and run `composer check` again.
2. In the main checkout, merge it fast-forward: `git merge --ff-only <topic>`, then `git push origin main`.
3. Wait for CI on that push to pass (`gh run watch`). If it fails, fix it on `main` before anything else lands.
4. Remove the worktree (below).

## Remove the worktree

Run `bin/worktree remove <topic>` in the main checkout. The command removes the folder, then deletes the app's container, volume and image. The command deletes the branch only if `main` contains the branch. If the worktree has uncommitted changes, the command stops and keeps everything. Commit or discard the changes, then run the command again.
