---
name: commit-message
description: Write commit messages, pull request titles and descriptions, and the Merge Checklist comment in this package's format, a changelog part for the developers who use the package and then a technical part for the engineers who maintain it. Use it whenever you commit, amend or reword a commit, open or update a pull request, add a fix found in review, or convert an older commit message or pull request description to the format. Use it for a quick "commit this" too, and alongside the mr-stack skill when a series of pull requests is opened.
---

# Commit Message

The rules are in `CONTRIBUTING.md` under **Commit Messages and Pull Requests**. Read that section first and follow it. This skill adds the procedure, a template for the Merge Checklist comment, and a checker.

A pull request's description becomes its merge commit message, so everything here applies to descriptions as much as to commits.

## 1. Gather

- Read the whole diff that the message covers: `git diff --cached` for a commit, and `git diff origin/main...HEAD` for a pull request. Read the code, not just the file list.
- Collect what the diff can't show: the problem being solved, the decisions made along the way and their reasons, what was left alone on purpose, and which tests prove the change.

## 2. Write the changelog part

- List what a developer who uses the package notices: a method or its arguments, a config key, an environment variable, an exception or its message, a log event or its context, a default, a supported PHP or Laravel version, or a step they take when they upgrade. Each one is a bullet.
- Decide from the diff, not from the commit type. A one-line `fix:` can change what developers see, and a large refactor can change nothing.
- Tag each bullet with its category, list them in the category order, and keep each one to one or two short sentences in the developer's words.
- When developers notice nothing, write `- None.` and the reason.

## 3. Write the technical part

- Open with a paragraph on what was wrong or missing and what the change does about it.
- Write one bullet per area, naming the identifiers a future engineer would search for, in backticks.
- Add `Decisions:`, `Left in place:`, and `Tests:` when they have something to say. Write a decision as the choice and its reason, never as who made it.
- Leave out the session, the stack position, pull request numbers, and test counts. They go in the Merge Checklist comment.

## 4. Check

Save the message to a file outside the repository, and run:

```bash
python3 .claude/skills/commit-message/scripts/check_message.py <message file>
python3 .claude/skills/commit-message/scripts/check_message.py --description --title "<title>" <description file>
```

It checks the subject, the labels and their order, the bullet categories and their order, line length, `#` lines, Markdown, pull request numbers, and stack positions. Fix everything it reports. It can't tell whether a bullet is true or whether readers would notice, so reread the message against the diff before you use it.

## 5. Commit

```bash
git commit --cleanup=whitespace -F <message file>
```

With `-F` and `--cleanup=whitespace`, Git keeps the message as written. End it with the attribution trailers that the session specifies.

To reword a commit, use `git commit --amend --cleanup=whitespace -F <message file>`, or a `git rebase` with an `exec` step that runs it. Never reword in an editor, because Git deletes every line that starts with `#` when a message passes through one.

## 6. Open or update the pull request

Run `gh` from the repository's root, so that it finds the repository on GitHub.

- **Title.** The subject line of the merge commit to be, at most 65 characters, because GitHub adds the pull request's number to it when it merges, as in `(#12)`.
- **Description.** The body for the whole pull request: for one commit, exactly its body. End it with the attribution line that the session specifies for pull request descriptions, as plain text without a link (ex. `🤖 Generated with Claude Code`), since the format allows no links. Run the checker with `--description` and `--title` before you open or update it. Open it with `gh pr create --base main --title "<title>" --body-file <description file>`.
- **Merge Checklist comment.** Post it right after opening, so it's the first comment: `gh pr comment <number> --body-file <checklist file>`. Use this template, and drop any line that has nothing to say:

  ```markdown
  ## Merge Checklist

  **Depends on.** The pull requests this one needs first, by full reference (ex. `boldlygrow/audit-log#3`), and why. Its place in a stack, if it's in one.

  **Testing.** What ran, and how the results compare with `main`, with any failures by name.

  **Changed since it was opened.** Added when review changes the pull request: what changed and in which commit.

  ### Before Merge

  - [x] Something already confirmed, and what was found.
  - [ ] Something a person still has to confirm.

  ### After Merge

  - [ ] Release `X.Y.Z` as **Releasing** in `CONTRIBUTING.md` describes, or say which release this waits for.
  - [ ] Require `X.Y.Z` in the packages that depend on this one, once Packagist shows it.
  ```

  Write each checklist item as something a person has to do or confirm. When a step depends on another pull request or a release, name it and say why.

When review changes the pull request:

1. Commit the fix with its own message.
2. Read the current description from GitHub (`gh pr view <number> --json body --jq .body`), since someone may have edited it there, and a body file kept elsewhere can be out of date.
3. Update the description so that it describes the final result, check it, and save it with `gh pr edit <number> --body-file <description file>`.
4. Update the Merge Checklist comment. Find its ID with `gh api 'repos/{owner}/{repo}/issues/<number>/comments' --jq '[.[] | select(.body | startswith("## Merge Checklist"))][0].id'`, and save it with `gh api --method PATCH 'repos/{owner}/{repo}/issues/comments/<id>' -F body=@<checklist file>`. `gh` fills in `{owner}` and `{repo}` from the repository that you run it in.

## Converting an older message or description

Older pull request descriptions have a `## What's changing` heading, bold lead-ins, a testing paragraph, and a merge checklist. Older commits have prose bodies, and Dependabot's descriptions are release notes and commit lists. To convert one:

- Keep every fact that explains the code, and move it into the part where it belongs. Don't add reasons that the source doesn't give. If it doesn't say why, say what changed and leave the why out.
- Check each claim that the diff can confirm, such as a method, a default, a limit, a count, or a file name, and correct any that the diff contradicts. Sources are sometimes wrong, and a converted message repeats a mistake as fact.
- Build the changelog part from what the source says developers notice, its compatibility note, and the changelog entry it added, if it added one. Read the diff when it's unclear whether developers notice, or when the source is thin.
- Build the technical part from the opening paragraph and the bold lead-ins. Remove the bold, keep the identifiers in backticks, and rewrap at 72.
- **Left in place on purpose** becomes `Left in place:`. A choice credited to a person or a date becomes a `Decisions:` bullet with its reason.
- Move the testing numbers, the stack position, **Changed after it was opened**, and the checklists into the Merge Checklist comment of an open pull request. For a pull request that already merged, leave them out of the new message, because they stay on the pull request on GitHub.
- Run the checker on the result.
