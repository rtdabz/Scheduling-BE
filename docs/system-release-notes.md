# Publishing TCCSched release notes

Start each release by checking `git status --short` in both the backend and
frontend repositories. Review the staged and unstaged diffs and any new files.
Document verified user-facing changes that are going into the same deployment.

Keep the title, date, summary, and status in `releases/v1.2.0.json`, with the
filename matching the version. Put the changes in the matching `releases/v1.2.0/`
folder. TCCSched combines those files and groups changes by module automatically
when it publishes the release. Keep the title and summary appropriate for every
role receiving a change.

```json
{
  "version": "v1.2.0",
  "title": "Scheduling improvements",
  "release_date": "2026-12-09",
  "summary": "See which classes still need a time before you build a schedule.",
  "status": "draft"
}
```

For example, save the scheduling changes in `releases/v1.2.0/schedule-management.json`.

```json
{
  "module": "Schedule Management",
  "changes": [
    {
      "category": "improved",
      "description": "See which classes still need a time before you start building a schedule.",
      "roles": ["program_head", "secretary", "director"]
    }
  ]
}
```

Supported categories are `new`, `improved`, `fixed`, and `changed`. Each
change names one or more existing account roles explicitly. Include `director`
when the change also applies to Directors.

Write each description in a short sentence or two. Say what people will see or
what they can do now, and use the screen and button names they already know.
Use words like “classes that already have a time” for “plotted meetings.”

Set the finalized manifest's status to `published` and include it in the same
backend deployment as its changes. TCCSched assembles and publishes the notes
on the first authenticated What's New check after deployment.
Drafts remain private. A release with an invalid note stays unpublished and the
application logs the problem. Backend deployments use the normal migrations for
`scheduling_db`.

TCCSched saves the release, changes, and audiences together. Use a new version
for additional changes. Redeploying a version preserves its publication timestamp
and acknowledgments. Users see the newest release that has changes for their role
and that they have yet to acknowledge.
