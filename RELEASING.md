# Releasing the Orchard WordPress plugins

Merge feature and fix PRs to `main` as they are ready. Keep the current plugin version, stable tag and released ZIPs in place between releases. When enough changes are ready to ship, prepare **one release PR for one plugin**. Orchard Page Cache and Orchard Object Cache have independent version numbers.

| Stage | Result |
| --- | --- |
| Merge an ordinary PR | CI tests the source. The current published release stays available. |
| Prepare a candidate | A branch contains the proposed version, changelog and installable ZIP. |
| Open the release PR | CI tests the ZIP. Maintainers can download the same file for staging. |
| Merge the release PR after CI and staging pass | GitHub publishes that ZIP as an asset on a release tagged for the plugin. |
| Update a production site or submit to WordPress.org | A separate deployment or submission decision. |

## 1. Prepare a candidate

1. Open **Actions → Plugin release → Run workflow** on GitHub. Choose the **main** branch.
2. Select the plugin, enter a new numeric version such as `1.2.22`, and write user-facing changelog notes covering the changes since its previous release.
3. Open the completed workflow run and follow **Open the release PR to run candidate CI** in its summary. Create the PR against `main` with your GitHub account. This step starts the PR checks.
4. Check the diff. The release updates the selected plugin’s version header, WordPress.org stable tag, changelog, translation metadata, download links and ZIP. Orchard Page Cache also has a runtime release constant.

The release branch is named `release/<plugin>/<version>`. Keep that name through merge. Each plugin’s `releases/` directory keeps its two most recent versions. Preparing a release adds the candidate ZIP, retains the previous stable ZIP for upgrade testing and rollback, and removes older ZIPs for that plugin. Published assets remain available on GitHub Releases.

## 2. Test the exact ZIP

In the release PR, open **Checks → Orchard plugin checks** and follow **Download the candidate ZIP** in the workflow summary. The download points to the candidate commit. On macOS, run `shasum -a 256 downloaded-file.zip` and compare the result with the SHA-256 in that summary.

CI compares every ZIP member with the tracked plugin source. It installs the ZIP on a fresh WordPress site and runs the existing plugin suite. It also upgrades an active installation from the previous ZIP, checks the installed version and verifies a saved setting survives. The Page Cache suite exercises standard and early delivery. The Object Cache suite exercises Redis persistence and recovery. Wait for the required **Orchard CI** check.

On a staging copy of your site, first record the installed version and a setting you want to preserve. In **Plugins → Add Plugin → Upload Plugin**, choose the downloaded ZIP and replace the installed version. Confirm the plugin is active and the setting is preserved.

- **Orchard Page Cache** — Open its settings guide from the admin screen. At the origin, request a public page twice without cookies and check for a cache hit. Edit a staging post and verify the next request shows the edit. Use staging Cloudflare credentials if testing the integration.
- **Orchard Object Cache** — Use a staging Redis namespace. Run `wp orchard-cache health`, then verify a value written in one WordPress request can be read and deleted in a second. Check the settings screen and Site Health.

If a check fails, keep the PR open. If the plugin source changes on the release branch, update the notes as needed and repack from that checkout:

```sh
python3 .github/scripts/plugin-release.py repack orchard-page-cache 1.2.22
```

Commit the corrected ZIP and source to the same PR. Rerun CI and download the new candidate for staging. The checksum identifies the candidate you tested. Closing the PR without merging cancels publication.

## 3. Publish and verify

Merge the release PR when you are ready to publish. The **Plugin release → publish** job checks the successful PR CI result and verifies the archive against the reviewed PR and the merged source. It creates a tag at the merge commit, attaches the existing ZIP to a draft GitHub Release, downloads and compares the attachment, then publishes it.

Tags are scoped to each plugin, for example `orchard-page-cache/v1.2.22` and `orchard-object-cache/v1.3.18`. Open the release under **GitHub → Releases** and use the named plugin ZIP under **Assets**. GitHub’s generated source archives contain the entire repository.

If publication is interrupted after merge, inspect the failed step and rerun the failed job from that workflow run. It can resume a partially uploaded draft and verifies the asset before publishing. A conflicting tag or mismatched asset needs investigation. Use a new version for changes to an already published plugin.

## Clean up a published release branch

After publication, confirm the release PR is merged into `main` and the published GitHub Release contains the named plugin ZIP. Check that the branch has no newer commits or open PRs, then delete the merged `release/<plugin>/<version>` branch. Keep the version tag and release asset available for downloads.
