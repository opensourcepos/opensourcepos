# GitHub Actions

This document describes the CI/CD workflows for OSPOS.

## Build and Release Workflow (`.github/workflows/build-release.yml`)

### Build Process
- Setup PHP 8.2 with required extensions
- Setup Node.js 22
- Install composer dependencies
- Install npm dependencies
- Build frontend assets with Gulp

### Docker Images
- Build and push `opensourcepos` Docker image for multiple architectures (linux/amd64, linux/arm64)
- On `master`: tagged `master` and `<sha>`
- On other branches: tagged `<branch>-<sha>`
- On a semver tag (e.g. `3.4.2`): tagged `<version>` and `latest`
- The version number is never stamped onto `master`/branch builds — it only appears on tag releases
- Pushed to Docker Hub

### Releases
- Create distribution archives (tar.gz, zip)
- Create/update GitHub "unstable" release on master branch only

## Required Secrets

To use this workflow, you need to add the following secrets to your repository:

1. **DOCKER_USERNAME** - Docker Hub username for pushing images
2. **DOCKER_PASSWORD** - Docker Hub password/token for pushing images

### How to add secrets

1. Go to your repository on GitHub
2. Click **Settings** → **Secrets and variables** → **Actions**
3. Click **New repository secret**
4. Add `DOCKER_USERNAME` and `DOCKER_PASSWORD`

The `GITHUB_TOKEN` is automatically provided by GitHub Actions.

## Workflow Triggers

- **Push to master** - Runs build, Docker push (`master` + `<sha>` tags), and creates/updates the `unstable` release
- **Push to other branches** - Runs build and Docker push (`<branch>-<sha>` tag)
- **Push a semver tag** (e.g. `3.4.2`) - Runs build and Docker push (`<version>` + `latest` tags)
- **Pull requests** - Runs build only (PHPUnit tests run in parallel via phpunit.yml); no Docker push

## Existing Workflows

This repository also has these workflows:
- `.github/workflows/main.yml` - PHP linting with PHP-CS-Fixer
- `.github/workflows/phpunit.yml` - PHPUnit tests (runs on all PHP versions 8.2-8.5)
- `.github/workflows/php-linter.yml` - PHP linting

## Testing

PHPUnit tests are run separately via `.github/workflows/phpunit.yml` on every push and pull request, testing against PHP 8.2, 8.3, 8.4, and 8.5.

To test the build workflow:
1. Add the required secrets
2. Push to master or create a PR
3. Monitor the Actions tab in GitHub

## Action lockfile

The commit of every action the workflows use is recorded in `.github/workflows/actions.lock`, and the runner uses that commit. After adding a workflow or changing a `uses:` line, run `gh actions-lock` at the repository root and commit the updated lockfile with the change. It is a GitHub CLI extension: `gh extension install github/gh-actions-lock`. See [GitHub's how-to](https://docs.github.com/en/actions/how-tos/secure-your-work/lock-workflow-dependencies).
