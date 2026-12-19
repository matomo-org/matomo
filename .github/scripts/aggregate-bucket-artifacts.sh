#!/usr/bin/env bash
#
# Repacks the bucket processed-files directories (downloaded by
# actions/download-artifact@v4 with merge-multiple in the collect job) into one
# tarball and POSTs it to builds-artifacts.matomo.org as the canonical
# artifact_name=system.plugin or system, so DevelopmentSyncProcessedSystemTests
# keeps fetching the merged archive at the URL it already hardcodes.
#
# Required env:
#   ARTIFACTS_PASS       upload auth key (POST query param)
#   GITHUB_REPO          owner/name
#   GITHUB_BRANCH        branch the run is for
#   GITHUB_RUN_ID        build_id on upload
#   GITHUB_RUN_NUMBER    build_entity_id on upload
#   ARTIFACT_NAME        system.plugin (plugin suites) or system (core suite)
#   BUCKET_FILES_DIR     directory where bucket processed-files have been
#                        merged by actions/download-artifact. Files within are
#                        laid out as <Plugin>/tests/System/processed/<file>
#                        (the longest-common-ancestor strip done by the
#                        download action turns the on-disk plugins/<P>/tests/
#                        System/processed/<file> path into that shape), or
#                        flat for the core suite.
#
set -euo pipefail

: "${ARTIFACTS_PASS:?}"
: "${GITHUB_REPO:?}"
: "${GITHUB_BRANCH:?}"
: "${GITHUB_RUN_ID:?}"
: "${GITHUB_RUN_NUMBER:?}"
: "${ARTIFACT_NAME:?}"
: "${BUCKET_FILES_DIR:?}"

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

if [ ! -d "$BUCKET_FILES_DIR" ] || [ -z "$(ls -A "$BUCKET_FILES_DIR" 2>/dev/null)" ]; then
  echo "::error::no bucket files found at $BUCKET_FILES_DIR; nothing to merge"
  exit 1
fi

cd "$BUCKET_FILES_DIR"

# The wildcard expansion is guarded so a bucket-set with no processed files at
# all (very unusual — would mean every test in every bucket either skipped or
# cleaned its outputs) fails loudly rather than producing an empty tarball.
shopt -s nullglob
if [ "$ARTIFACT_NAME" = system.plugin ]; then
  matches=( */tests/System/processed/* )
else
  matches=( * )
fi
shopt -u nullglob
if [ "${#matches[@]}" -eq 0 ]; then
  echo "::error::no processed files in $BUCKET_FILES_DIR"
  exit 1
fi

file_count=${#matches[@]}
echo "::group::Merging $file_count file(s) into $ARTIFACT_NAME tarball"
printf '%s\n' "${matches[@]:0:20}"
echo "::endgroup::"

# Same flattening upload_artifacts.sh uses in github-action-tests, just
# without the leading plugins/ prefix (already stripped by download-artifact):
#   Goals/tests/System/processed/foo.xml -> Goals~~foo.xml
# DevelopmentSyncProcessedSystemTests::updatePluginsFiles globr's "*~~*" and
# explodes on "~~" to demultiplex back into plugin dirs (CoreConsole/Commands/
# DevelopmentSyncProcessedSystemTests.php:147-155). Core files are already flat.
tar --exclude='.gitkeep' -cjf "$work/$ARTIFACT_NAME.tar.bz2" \
  "${matches[@]}" \
  --transform 's/\/tests\/System\/processed\//~~/'

echo "::group::Uploading merged archive as artifact_name=$ARTIFACT_NAME"
base_url="https://builds-artifacts.matomo.org"
auth="auth_key=$ARTIFACTS_PASS&repo=$GITHUB_REPO&build_id=$GITHUB_RUN_ID&build_entity_id=$GITHUB_RUN_NUMBER&branch=$GITHUB_BRANCH"
curl -X POST --fail --retry 3 \
  --data-binary "@$work/$ARTIFACT_NAME.tar.bz2" \
  "$base_url/build?$auth&artifact_name=$ARTIFACT_NAME"
echo "::endgroup::"

echo ""
echo "Aggregation complete. Merged $file_count file(s) into $ARTIFACT_NAME.tar.bz2"
