# Contributing Guide

This project does not have formalized or rigid contribution processes. We keep it simple and subscribe to a "see something, say something" philosophy with a "if it's broken, figure out where and fix it". Due to the simple architecture, it's likely that any problems encountered can be fixed within a single method or with a find and replace of a repeated line of code.

Please consider these to be guidelines. If in doubt, please create an issue and tag the [maintainers](README.md#maintainers) to discuss.

## Feature Requests and Ideas

> **Disclaimer:** This is not an official package maintained by any company. Please use at your own risk and create pull requests for any bugs that you encounter.

We do not maintain a roadmap of feature requests, however we invite you to contribute and we will gladly review your pull requests.

## Code Contributions

We have transitioned from issue-first to PR-first development. We will create an issue for any deferred work, however you can start contributing by creating a branch named `<type>/<short-slug>` after the change's subject (ex. `docs/readme-quick-start`) and opening a pull request. Write its commit messages and description as [Commit Messages and Pull Requests](#commit-messages-and-pull-requests) describes. In Claude Code, `/mr` does all of this for a change in your working tree: it writes the message, runs `composer prerelease`, pushes the branch, opens the pull request with its Merge Checklist comment, and watches the checks.

Before assigning your pull request to a maintainer, run `composer prerelease` and review the GitHub Actions checks on the pull request for any errors.

All pull requests can be assigned to one or all of the maintainers at your discretion. It is helpful to add a comment with any context that the maintainer/reviewer should know or be on the look out for.

### Checks

Every check that CI runs is a script in `bin/`, so you can run the same checks locally before you push.

| Command | Script | Checks |
|---------|--------|--------|
| `composer prerelease` | `bin/test_prerelease.sh` | Runs every script below, in order, and stops at the first failure. |
| | `bin/test_composer.sh` | `composer validate --strict`, which catches `composer.json` problems before Packagist does. |
| `composer lint` | `bin/test_code_style.sh` | Code style with [Laravel Pint](https://laravel.com/docs/pint), without changing files. Run `vendor/bin/pint` to fix the reported files. |
| `composer analyse` | `bin/test_phpstan.sh` | Static analysis (see [Static Analysis](#static-analysis)). |
| `composer test` | `bin/test_unit.sh` | The Pest test suite (see [Testing](#testing)). |
| | `bin/dep_vuln.sh` | `composer audit`, which reports security advisories and abandoned packages. `composer.lock` is not committed, so run `composer update` first. |

The CI workflow in `.github/workflows/ci.yml` runs the tests on every PHP and Laravel version that `composer.json` supports. `bin/ci_matrix.php` reads the versions from the `php` and `illuminate/support` constraints, so the matrix changes with `composer.json`. When a new Laravel major is released, add it to `LARAVEL_VERSIONS` in `bin/ci_matrix.php`.

The tooling files are the same in each of the BoldlyGrow Laravel packages ([audit-log](https://github.com/boldlygrow/audit-log), [gitlab-api-client](https://github.com/boldlygrow/gitlab-api-client), [google-api-client](https://github.com/boldlygrow/google-api-client), and [okta-api-client](https://github.com/boldlygrow/okta-api-client)). This covers `bin/`, `.github/`, `.claude/skills/`, `phpstan.neon`, `pint.json`, `phpunit.xml`, `.gitignore`, and `.gitattributes`. If you change one of them, make the same change in the other packages.

### Testing

The package uses [Pest](https://pestphp.com/) (on top of PHPUnit) with [Orchestra Testbench](https://github.com/orchestral/testbench) to boot a lightweight Laravel container for feature tests. The suite lives in `tests/Feature` and covers connection validation, `GET`, `POST`, `PUT`, and `DELETE` requests, pagination, the exception and log event for each response status code (including the Cloudflare `52x` responses), exception messages, and request data log filtering.

```bash
composer install
composer test
```

`TestCase` calls `Http::preventStrayRequests()`, so every GitLab endpoint that a test calls must be faked with `Http::fake()`. No test can reach the network. Please add or update tests for any behavior you change.

### Static Analysis

The package is analyzed with [Larastan](https://github.com/larastan/larastan) (PHPStan) at the level in `phpstan.neon`, which is level 8.

```bash
composer analyse
```

Fix errors instead of adding them to a baseline. If an error can't be fixed, add a `// @phpstan-ignore <identifier> (<reason>)` comment on that line. `reportIgnoresWithoutComments` is enabled, so an ignore without a reason in parentheses is reported as an error.

### Commit Messages and Pull Requests

Git history is where this package explains itself. Every commit message and every pull request description says what changed for the developers who use the package, then what changed in the code and why, for the engineers who maintain it. Pull requests merge with a merge commit, and GitHub fills in its message from the pull request's title and description, so the explanation stays in Git, where `git log` and `git blame` can read it without GitHub.

This section is the same in each of the BoldlyGrow Laravel packages. If you change it, make the same change in the other packages, and in `.claude/skills/commit-message/`, which Claude Code follows when it writes a message.

#### The Shape of a Message

```text
feat: add a paginate option to ApiClient::get()

Changelog:
- Added: `ApiClient::get()` takes a `paginate` argument. Set it to
  `false` to return only the first page. It defaults to `true`, so
  existing calls still follow every page.

Technical:
`get()` followed every `next` link in Okta's response and merged the
pages, so a request with a small `limit` still read the whole
collection. A caller that only wanted to prove it could read an
endpoint had no way to stop after the first page, and in a large org
that cost one request per record.

- `ApiClient::get()` gains a `paginate` parameter, last so that
  positional calls are unaffected. With `false`, it doesn't look for a
  `next` link, and it returns the first page.
- `README.md` gains a Reading only the first page section.

Left in place:
- The `next` link parsing and the logging for paginated results. With
  `paginate: false`, the client never reaches that path.

Tests:
- A response with a `next` link returns the first page after exactly
  one request.

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
```

#### Subject Line

- Use a [Conventional Commits](https://www.conventionalcommits.org/en/v1.0.0/) subject, `type(scope): summary`, in lowercase and at most 72 characters, that says what the change does. Code names keep their case.
- Add `!` before the colon when the change is breaking for the developers who use the package, as in `feat!:`. A breaking change needs a major release.
- A pull request's title becomes its merge commit's subject, so the same rules apply to the title. GitHub adds the pull request's number to that subject when it merges, as in `(#12)`, so keep the title to 65 characters, and the subject stays within 72.

#### The Changelog Part

The message starts with a `Changelog:` line, and this part is written for the developers who use the package: what they call, configure, catch, or see in their logs, and what they have to do when they upgrade.

- Write one bullet for each change, and start it with its category: `Breaking`, `Added`, `Changed`, `Deprecated`, `Removed`, `Fixed`, or `Security`. List the bullets in that order. They're the categories of `CHANGELOG.md`, which `/changelog` drafts from these bullets at release time, plus `Breaking` for a change that needs a major release.
- Keep the sentences short and in the reader's words. Name what they'd search for, such as a method, an argument, a config key, an environment variable, an exception, or a log event.
- Say why when a reader would wonder. Every `Breaking` bullet says what the reader has to do.
- A changed default is a `Changed` bullet, or a `Breaking` one if readers have to act.
- When nothing changes for readers, write `- None.` and the reason, such as `- None. Test-only change.` Never leave this part out, so that a missing part is always a mistake.

#### The Technical Part

After a blank line, a `Technical:` line starts the part written for an engineer who wasn't there.

- Open with a paragraph that says what was wrong or missing, and what the change does about it.
- Then write one bullet for each area that changed, such as a class, the config file, the service provider, a command, the tests, the CI workflow, or the docs. Name the files, classes, methods, config keys, environment variables, log events, and exception messages, so that `git log --grep` and `git log -S` find them.
- Explain what the diff doesn't show: an edge case, an ordering constraint, or why the simpler approach doesn't work.
- Add these labelled parts afterward, in this order, only when they have something to say:
  - `Decisions:` lists each choice that was made and its reason, including the alternative that lost.
  - `Left in place:` lists what a reader would expect this change to touch but it doesn't, and why.
  - `Tests:` lists the tests that were added or changed, and what each one proves.

#### Formatting

- Wrap the body at 72 characters, and indent a bullet's continuation lines by two spaces. A single word that's longer, such as a file path, can run over.
- Put code names in backticks, and use no other Markdown: no headings, bold, links, tables, images, checkboxes, or HTML.
- Never start a line with `#`. Git deletes those lines whenever a message is edited, for example by `git commit --amend` or `git rebase -i`.
- Describe the code and the reasons for it. Leave out who decided, which session or tool found something, the pull request's place in a stack, and how many tests passed. Those belong in the Merge Checklist comment.
- Refer to another change by its subject line, not by its pull request number.
- Trailers such as `Co-Authored-By:` go last, after a blank line.

In Claude Code, the `commit-message` skill writes a message in this format, and its `scripts/check_message.py` checks the shape: `python3 .claude/skills/commit-message/scripts/check_message.py <message file>`.

#### Pull Requests

- The description is the merge commit's body, in the same two parts, covering the whole pull request. For a pull request with one commit, it's that commit's body. Whatever the description says at merge time is written into Git, so when review changes the pull request, update the description before it merges.
- Everything a reviewer needs that doesn't belong in Git goes in the first comment, headed **Merge Checklist**. That's what the pull request depends on, what was tested and how the results compare with `main`, what changed since it was opened, and the before-merge and after-merge checklists.
- Fix what review finds in a new commit with its own message. Its changelog part is often `- None.`, because the description already says what the pull request does as a whole.
- Dependabot writes its own descriptions. Before you merge one of its pull requests, replace the description with one in this format.
- Every package uses these settings under **Settings › General › Pull Requests**, which only an admin can change:
  - **Allow merge commits**, with the default commit message set to **Pull request title and description**.
  - **Allow squash merging** and **Allow rebase merging** turned off. A squashed pull request makes the next one in its stack conflict, and the merge commit already carries the explanation.
  - **Automatically delete head branches** turned on, so that GitHub moves a stacked pull request to `main` when the one below it merges.

#### Reading the History

- `git log --first-parent main` shows one explained entry for each pull request.
- `git log` shows every commit, and `git blame` leads to the commit that wrote a line.
- `git log --first-parent --grep='^- Breaking:' <tag>..main` lists the breaking changes since a release.

### Changelog

Release notes live in the root `CHANGELOG.md`, newest release first. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) with two project-specific additions.

Pull requests don't edit `CHANGELOG.md`. When you release, run `/changelog` (or `/changelog 5.1.0`) in Claude Code to draft the next entry from the changelog parts of the merge commits since the last tag (see [Commit Messages and Pull Requests](#commit-messages-and-pull-requests)). The skill in `.claude/skills/changelog/` follows the rules below. Use the 5.0.0 entry as the example for a major release, and the 4.2.0 entry for a minor release.

#### Format

- Each release is an `h2` heading of the form `## [5.0.0] - 2026-10-31`, with a matching link reference at the bottom of the file. Because the historical git tags are two-component (`4.2`, `3.0`), those link references point at the real tag names even though the heading uses the full `X.Y.Z` label.
- Categories are `h3` and use Keep a Changelog's vocabulary — **Added**, **Changed**, **Deprecated**, **Removed**, **Fixed**, **Security** — plus **Overview** and **Upgrade Steps**, which are reserved for major releases. Omit any category with nothing to report; do not write "none this release".
- Deprecations and removals go in their own category. Do not bury them inside **Changed**, where nobody looking for them will find them.
- Every non-trivial entry carries a `**Why:**` sub-bullet explaining the reasoning, and a `**How:**` sub-bullet wherever a consumer has to take action. This rationale is the point of the changelog — an entry that only restates the diff is not worth writing.
- Start each entry that has details with a short bold headline that says what changed (ex. `**Exception messages include the reason that GitLab returned**`), and put the details, `**Why:**`, and `**How:**` in sub-bullets underneath. Keep each sub-bullet to one or two sentences so the headlines can be skimmed. A one-line entry with no details does not need the bold.
- Large releases may group entries under `h4` thematic subheads inside a category (see 4.0.0's **Changed**).
- Tag releases as `X.Y.Z` with no `v` prefix.

#### What to Include

- Write for people who use the package, and describe each change relative to the previous release tag. Something that was added and then changed or removed before a release never shipped, so leave it out.
- Read the diff, not just the changelog parts of the merge commits. A one-line change labeled `fix:` can change behavior for existing users.
- A `Breaking` bullet in a merge commit calls for a major release. List the change under the category that fits, usually **Changed** or **Removed**, with a `**How:**` sub-bullet, and give it a step in **Upgrade Steps**.
- A changed default value is a behavior change. List it under **Changed** with a `**How:**` sub-bullet for the users it affects, and check that the config file, the code fallbacks, the tests, and the README all agree on the new default.
- Leave out changes that don't affect users, such as CI, lint fixes, and test refactors, unless they change what users can rely on (for example, the supported PHP or Laravel versions).

#### Releasing

1. Choose the version. Use a major version for breaking changes, including dropping a PHP or Laravel version, a minor version for new features or a changed default, and a patch version for bug fixes and documentation only. A `Breaking` bullet or a `!` subject since the last tag calls for a major version.
2. Update `main`, check that its CI checks pass, and run `/changelog X.Y.Z`. It adds `## [X.Y.Z] - YYYY-MM-DD` with the release date at the top of `CHANGELOG.md`, and `[X.Y.Z]: https://github.com/boldlygrow/gitlab-api-client/compare/<previous tag>...X.Y.Z` to the link references at the bottom.
3. If `README.md` links to the release section (the **Upgrade Guide** links the latest major release), update the anchor, since it includes the date (ex. `#500---2026-10-31`).
4. Commit `CHANGELOG.md`, and `README.md` if it changed, to `main` as `release: X.Y.Z`, in the format that [Commit Messages and Pull Requests](#commit-messages-and-pull-requests) describes, with `- None. These are the X.Y.Z release notes.` as its changelog part.
5. Push the commit, then tag it `X.Y.Z` and push the tag. Packagist can take up to 15 minutes to show the release.

### Dependencies

This package intentionally depends only on the individual `illuminate/*` components it uses (`config`, `http`, `log`, `support`) rather than the full `laravel/framework`, plus [boldlygrow/audit-log](https://github.com/boldlygrow/audit-log) for logging and `nesbot/carbon` for request durations.

When adding functionality, prefer a specific `illuminate/*` component over pulling in the framework, and add new `require` entries with the same version span as the existing ones (ex. `^12.0 || ^13.0`). Dropping a PHP or Laravel version is a breaking change that needs a major release.

### Laravel Test Application

You can create a new Laravel application for a specific version to perform local testing with. This allows you to easily use Tinkerwell for each respective Laravel version.

```bash
# Set temporary environment variable
export SDK_LARAVEL_VERSION=13
cd ~/Code
# Create new Laravel projects
composer create-project laravel/laravel:^${SDK_LARAVEL_VERSION}.0 laravel${SDK_LARAVEL_VERSION}-pkg-test
# Create symlinks in directory
mkdir -p laravel${SDK_LARAVEL_VERSION}-pkg-test/packages/boldlygrow
ln -s ~/Code/gitlab-api-client ~/Code/laravel${SDK_LARAVEL_VERSION}-pkg-test/packages/boldlygrow/gitlab-api-client
# Custom repository location configuration
cd ~/Code/laravel${SDK_LARAVEL_VERSION}-pkg-test
composer config repositories.gitlab-api-client '{"type": "path", "url": "packages/boldlygrow/gitlab-api-client"}' --file composer.json
composer require boldlygrow/gitlab-api-client:dev-main
php artisan vendor:publish --tag=gitlab-api-client
# Unset temporary environment variable
unset SDK_LARAVEL_VERSION
```

You can link this package into an existing Laravel application using the following commands.

```bash
cd ~/Code/my-project-name

mkdir -p packages/boldlygrow
ln -s ~/Code/gitlab-api-client packages/boldlygrow/gitlab-api-client
composer config repositories.gitlab-api-client '{"type": "path", "url": "packages/boldlygrow/gitlab-api-client"}' --file composer.json
composer require boldlygrow/gitlab-api-client:dev-main
php artisan vendor:publish --tag=gitlab-api-client
```

## Custom Application Configuration

### Configuring Your Application with Working Copies of Packages

When you run `composer install`, you will get the latest copy of the packages from Packagist. However, you won't be able to see real-time changes if you change any code in the packages.

You can mitigate this problem by creating a local symlink for the package inside of your application that you're using for development and testing. By symlinking the packages into the newly created `packages` directory, you'll be able to preview and test your work without doing any Git commits (bad practice).

```bash
# Pre-Requisite (you should already have this)
# You can use any directory you want (if not using ~/Code)
cd ~/Code
git clone https://github.com/boldlygrow/gitlab-api-client.git
```

```bash
cd ~/Code/{my-laravel-app}
mkdir -p packages/boldlygrow
cd packages/boldlygrow
ln -s ~/Code/gitlab-api-client gitlab-api-client
```

### Configure Local Composer Repository

Credit: [https://laravel-news.com/developing-laravel-packages-with-local-composer-dependencies](https://laravel-news.com/developing-laravel-packages-with-local-composer-dependencies)

A `path` repository symlinks the package into `vendor/` and loads its autoloader, so you don't need to add the package's namespace to your application's `autoload.psr-4`.

```bash
cd ~/Code/{my-laravel-app}

composer config repositories.gitlab-api-client '{"type": "path", "url": "packages/boldlygrow/gitlab-api-client"}' --file composer.json

composer require boldlygrow/gitlab-api-client:dev-main

# Package operations: 1 install, 0 updates, 0 removals
#  - Installing boldlygrow/gitlab-api-client (dev-main): Symlinking from packages/boldlygrow/gitlab-api-client
```

### Validation and Config Copy

```bash
php artisan vendor:publish --tag=gitlab-api-client

# Copied File [~/Code/gitlab-api-client/src/Config/gitlab-api-client.php] To [/config/gitlab-api-client.php]
# Publishing complete.
```

### Caching Problems

If you run into any classes or files that are renamed and are throwing `Not Found` errors, you may need to use the `composer dump-autoload` command.
