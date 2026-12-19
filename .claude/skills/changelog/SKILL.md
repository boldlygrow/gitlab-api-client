---
name: changelog
description: Draft or update the CHANGELOG.md entry for the next release of this package, in the project's Keep a Changelog style, from the changelog parts of the merge commits since the last tag. Use when asked to write release notes, generate or update the changelog, prepare a release, or choose the next version.
argument-hint: "[version]"
---

# Changelog

Draft the next `CHANGELOG.md` entry from the changes since the last release tag. The style and content rules are in `CONTRIBUTING.md` under **Changelog**. Read that section first and follow it. This skill only adds the procedure.

Pull requests don't edit `CHANGELOG.md`. Each one's description becomes its merge commit, with a `Changelog:` part written for the developers who use the package (see **Commit Messages and Pull Requests** in `CONTRIBUTING.md`), and this skill drafts the entry from those parts.

If the user gave a version (`$ARGUMENTS`), use it. Otherwise, propose one in step 3.

## 1. Gather the changes

- Find the last release tag with `git tag --sort=-v:refname | head -1`.
- Read each change on `main` since that tag with `git log --first-parent --format='%h %s%n%n%b' <tag>..HEAD`. Each merge commit carries its pull request's description: a `Changelog:` part with one tagged bullet per change, and a `Technical:` part that usually explains why. Skip `- None.` bullets.
- A commit with no `Changelog:` part predates the format. Older pull requests were squashed into one commit, or merged with GitHub's `Merge pull request` message. For a merge commit, read its pull request's commits with `git log <merge>^1..<merge>^2` and its diff with `git diff <merge>^1 <merge>`. For any other commit, read it with `git show <commit>`.
- Read the diff, not just the changelog parts: `git diff --stat <tag>`, then `git diff <tag> -- src composer.json` and any other file that changed, such as the config file or `README.md`. Check `git status` for uncommitted work that is part of the release.
- Read the existing `## [Unreleased]` section, if there is one. Keep its entries, correct any that the diff contradicts, and add what's missing.

The changelog parts are the first source. Each one was written with its change and reviewed with its pull request. They can still be wrong or incomplete, and a later pull request can change what an earlier one did, so check each one against the diff.

## 2. Classify each change

Compare each change with the behavior at the last tag, not with commits in between. Start from each bullet's tag, and check it against these rules, since its author may have filed it under the wrong category.

- Leave out anything that was added and then changed or removed since the last tag. It never shipped.
- A `Breaking` bullet calls for a major release. `CHANGELOG.md` has no **Breaking** category, so put the change under the category that fits, usually **Changed** or **Removed**, with a `**How:**` sub-bullet, and give it a step in **Upgrade Steps**.
- Treat a changed default value as a behavior change. Put it under **Changed** with a `**How:**` sub-bullet for the users it affects. Then find every place that sets the default (the config file, `?? <default>` fallbacks in `src/`, and the tests) and every place that documents it (config docblocks, `README.md`, and exception messages). Report any that disagree instead of writing around them.
- Leave out changes that don't affect users, such as CI, lint fixes, and test refactors, unless they change what users can rely on, such as the supported PHP or Laravel versions.

## 3. Choose the version

- **Major:** a `Breaking` bullet or a `!` subject, or any other breaking change to the public API, config keys, or supported framework versions.
- **Minor:** new features, or a changed default that alters behavior for existing users.
- **Patch:** bug fixes and documentation only.

Say which version the changes call for and why. Ask before using a lower version than that.

## 4. Write the entry

- Use `## [X.Y.Z] - YYYY-MM-DD` with today's date when releasing, or `## [Unreleased]` when the user isn't releasing yet.
- Follow the **Format** rules in `CONTRIBUTING.md`, and use the entries that it names as the examples for a major and a minor release.
- Expand the changelog bullets into entries. The bullets are short on purpose, and an entry needs its headline, details, `**Why:**`, and `**How:**`. The `Technical:` and `Decisions:` parts of the same merge commit usually say why. Merge bullets from several pull requests into one entry when they describe one change.
- Name the config keys, environment variables, classes, and methods that users would search for.

## 5. Update the links

- Add the link reference at the bottom of `CHANGELOG.md`, newest first, in the same form as the existing ones: `[X.Y.Z]: <repository URL>/compare/<previous tag>...X.Y.Z`. Use the real tag names from `git tag`, since some older tags have two components (ex. `4.2`).
- If `README.md` links to a release section, update the anchor when the heading or date changes. The anchor includes the date (ex. `#500---2026-10-31` for `## [5.0.0] - 2026-10-31`).

## 6. Check and report

- If `src/` or `composer.json` changed since the last tag, run `composer prerelease`.
- Don't commit, tag, or push unless the user asks. When they do, follow **Releasing** in `CONTRIBUTING.md`: the entry is committed to `main` as `release: X.Y.Z`, with a message in the format that **Commit Messages and Pull Requests** describes, and the tag goes on that commit. Tags are `X.Y.Z` with no `v` prefix.
- Report the version and why, anything that you left out and why, and any inconsistencies that you found.
