---
name: mr
description: Take one change from the working tree to a pull request that's ready for review, in one go. It works out why the change was made (asking the user when it can't tell), checks the change against the package's docs, comments and rules and finishes what's missing, runs `composer prerelease`, writes the commit message and its changelog part in the package's format, branches, commits, pushes, opens the pull request with its description and Merge Checklist comment, and sees the GitHub Actions checks through. Use it when the user types /mr, or asks to "open a PR for this", "PR this", "get this ready for review", or "commit, push and open a PR" for a change they made. Use it again on a branch whose pull request is already open, to push review fixes and update it. For work that covers more than one logic change, use mr-stack instead.
argument-hint: "[why you made the change, or anything else the pull request should say]"
---

# MR

The user has made a change, often a small one in their own checkout, and wants it in front of them as a pull request that's ready to review, without doing the branch, commit, push, description and checklist by hand. Invoking this skill is their go-ahead to branch, commit, push and open the pull request. Merging and release tags stay with a maintainer.

`$ARGUMENTS`, when given, is the user's own account of why they made the change or what the pull request should say. It outranks anything you infer.

## 1. Find the change

- Work in the repository that has the change. That's usually the working directory, but not always: a session started in one package may have just edited another. Run `git status` in the repositories the conversation touched.
- Run `git fetch`, then collect everything that's part of the change: staged and unstaged edits, untracked files that belong to it, and commits on the current branch that aren't on `origin/main`.
- Leave alone whatever isn't part of it. A checkout can have unrelated edits and stashes. If you can't tell whether a file belongs, ask (see step 2).
- One logic change is what a reviewer can describe in one sentence, together with its tests and docs. If the work covers more than that, say how you'd split it, and use the mr-stack skill if it's available.
- If the current branch already has an open pull request (`gh pr view --json number,state`), this is an update: go to **Updating an open pull request**.

## 2. Work out why

The why is the part of the message that only someone who was there can write, and it's what a future reader of `git log` needs most. Look for it in this order:

1. `$ARGUMENTS` and the conversation: a failing check, an issue, a bug the user described, a decision made earlier.
2. The diff and the code around it; `git log -S` and `git blame` on the lines it changes, because a constraint, a default or a workaround usually has a commit that says why it was there; linked issues; `README.md` and `CHANGELOG.md`.
3. For a dependency change, also the security advisories (`composer audit`, the Packagist advisory API), the dependency's release notes, and why the old constraint was what it was.

If you can't state the reason in a sentence you'd defend, ask the user before writing anything. Ask once, with AskUserQuestion. Offer the two or three likeliest reasons you found as options, each with its evidence, so they can pick one instead of typing. Put every other open question in the same call: a file you can't place, whether developers notice, a judgment call from step 3. Don't ask what the repository or the conversation already answers.

## 3. Check the change against the package, and finish it

A change is ready for review when nothing in the package contradicts it and nothing it needs is missing. The user's edit is often the core of the change but not all of it.

- Read `CONTRIBUTING.md`, and `CLAUDE.md` if there is one, for rules this kind of change sets off. For example, a new `illuminate/*` dependency uses the same version span as the existing ones, and dropping a PHP or Laravel version needs a major release.
- Search for what the change touches (methods, arguments, config keys, environment variables, log events, exception messages, defaults, versions) in `README.md`, the config file and its docblocks, other docblocks, the tests, and the skills. Update anything that still describes the old behaviour, in the same change.
- `CONTRIBUTING.md` lists the tooling files that are the same in every BoldlyGrow package. When the change touches one, each of the other packages needs the same change in its own pull request. Say so in the report, and offer to open them.
- When the change looks wrong by the package's own rules or by the evidence (a version floor that still has the advisory, or a default that the README contradicts), correct it, and say in the report exactly what you changed from the user's edit and why. When it's a judgment call rather than a clear rule, put it in step 2's question instead.
- Keep the pull request to its one change. List anything else you find in the report as a follow-up, and offer to file it as an issue.

## 4. Test it

- Run `composer prerelease`. It runs every check that CI runs: `composer validate`, Pint, PHPStan, the Pest suite, and `composer audit`. `composer.lock` isn't committed, so run `composer update` first when `vendor/` is older than `composer.json`.
- CI runs the suite on every PHP and Laravel version that `composer.json` supports, and your machine runs one of them. Say which in the **Testing** line.
- When a check fails, run it on `origin/main` before blaming the change. A failure that's already on `main` goes in the Merge Checklist by name, not in this pull request.
- Keep what ran and the results for the Merge Checklist's **Testing** line.

## 5. Write the message

Use the repository's `commit-message` skill. Read **Commit Messages and Pull Requests** in `CONTRIBUTING.md`, write the changelog part for the developers who use the package and then the technical part, and run its checker until it passes. Leave `CHANGELOG.md` alone: `/changelog` drafts it from the merge commits at release time.

Then reread the message against the final diff, because it goes into Git for good.

## 6. Branch, commit, push

- Name the branch `<type>/<short-slug>` after the subject, such as `fix/trace-without-arguments`. Branch from `origin/main` with `git switch -c <branch> origin/main`. It carries uncommitted edits across, and refuses rather than overwrite anything when they'd conflict. If the checkout has commits that aren't on `origin/main` and aren't part of this change, ask.
- Stage only the change's files, by path.
- Commit with the user's own Git identity and signing setup, which `git commit` picks up by itself: `git commit --cleanup=whitespace -F <message file>`. Don't override them with `-c` options.
- Push with `git push -u origin <branch>`.
- Leave the checkout on the new branch, and say so in the report, since review fixes go there too.

## 7. Open the pull request

1. **Description.** For a one-commit pull request, the commit's body; otherwise a body for the whole pull request. End it with the session's attribution line for pull request descriptions, if it has one, as plain text without a link (ex. `🤖 Generated with Claude Code`), not the commit trailers. Run the checker with `--description --title`.
2. **Open it** with `gh pr create --base main --head <branch> --title "<subject>" --body-file <description file>`. It prints the pull request's URL, which ends in its number.
3. **Merge Checklist.** Write it from the commit-message skill's template, and post it straight away so it's the first comment: `gh pr comment <number> --body-file <checklist file>`. Under **Before Merge**, tick what you've confirmed, and leave open only what a person has to do. Under **After Merge**, say whether the change goes out in its own release, and which version it calls for.

## 8. See the checks through

The pull request isn't ready for review while its checks fail because of this change.

- Run `gh pr checks <number> --watch --interval 30` with `run_in_background`, and carry on when it finishes. It exits 0 when every check passes, and non-zero when one fails. If it says that no checks were reported, the workflow hasn't started yet: wait a minute and run it again.
- For a failed check, find the run with `gh run list --branch <branch> --json databaseId,workflowName,conclusion`, and read the failed jobs' logs with `gh run view <run id> --log-failed`.
- If the change caused a failure, fix it in a new commit with its own message, push, and wait again. If the fix changes what the pull request does, update the description too.
- If the same job fails on `main` (`gh run list --branch main --limit 3`), name it in the Merge Checklist's **Testing** line, update the comment, and tell the user.

## 9. Report

Keep it short, since the review happens on GitHub. Give:

- The pull request link, its title, and the branch the checkout is on now.
- What you changed beyond the user's edit, and why, above all anything that differs from what they did.
- The check results, and what's still unticked on the Merge Checklist.
- Follow-ups, with an offer to file them as issues.

## Updating an open pull request

When the branch already has an open pull request, after review or because the user changed more:

1. Do steps 2 to 4 for the new part.
2. Commit it with its own message. Its changelog part is often `- None.`, because the description covers the pull request as a whole.
3. Push. Then update the description and the Merge Checklist comment as the commit-message skill describes, reading the live description first, since someone may have edited it. Add a **Changed since it was opened** line to the checklist.
4. Do steps 8 and 9.
