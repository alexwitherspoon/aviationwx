# GitHub Actions Setup

Repository secrets used by the CI workflows.

## Secrets

Add these under **Settings** > **Secrets and variables** > **Actions** > **New repository secret**.

| Secret | Required | Purpose |
| --- | --- | --- |
| `OPENWEATHERMAP_API_KEY` | no | Used by the weekly upstream API probes. The OpenWeatherMap tile test skips when unset. |
| `OPENROUTER_API_KEY` | no | Used by the weekly release to polish the release notes. Skipped when unset. |

`GITHUB_TOKEN` is provided automatically and does not need to be added.

## What runs when

- Pull requests and pushes to `main`: tests, lint, and CodeQL.
- Pushes to `main` also build and publish the container image to GHCR.
- Weekly: a CalVer release off `main`, plus link check, upstream API probes, and WMM coefficient verify.

## Troubleshooting

### Tests are failing

- Check the **Actions** tab for the failing job.
- Run the suite locally with `make test-ci` (or `make test-unit` for a faster subset).