# Mark-a-Spot Publisher

This module provides automatic publishing capabilities for service requests in Mark-a-Spot.

## Features

- Configurable automatic publishing of service requests based on:
  - Time elapsed since creation
  - Request status
  - Category-specific settings
- Respects intentional unpublishing by administrators
- Background processing via cron jobs

## Configuration

Navigate to **Admin → Configuration → Mark-a-Spot → Publisher Settings** (`/admin/config/markaspot/publisher`) to configure:

- Publishable status terms
- Default publishing period (days)
- Manual unpublish detection threshold
- Cron settings (enable/disable, interval)
- Allowed publication weekdays (`publish_weekdays`, keyed boolean map for ISO-8601 `1` = Monday through `7` = Sunday in the site time zone; defaults to all seven days)
- Category-specific overrides

## Weekday pause and publication revisions

When `publish_weekdays` sets a day to `false` (for example `6: false` and `7: false` for Saturday and Sunday), cron skips enqueueing on that day without advancing `markaspot_publisher.last_run`, and the queue worker suspends the queue (`SuspendQueueException`) so queued items stay intact until the next allowed weekday.

When overriding `publish_weekdays` via `settings.php`, always use keyed booleans and explicitly set paused days to `FALSE` (`[6 => FALSE, 7 => FALSE]` works on both fresh and upgraded sites; set all seven keys to `FALSE` or `NULL` to pause all days). Do not pass a partial positive-only map like `[1 => TRUE, ..., 5 => TRUE]`, because omitted keys default to enabled. Mixed list-over-map overrides fail closed.

Each automatic publication saves a new system revision (`uid 0`) with a revision log message describing the configured period and status ID (for example `Published automatically after 30 days (status #5).`). When `service_request` is enabled, the message is wrapped in the `civic.revision.v1` envelope alongside the `published` event. If a presave hook keeps the report unpublished, the save is rolled back so no bogus publication revision is written, and the report is placed on unpublish hold so it does not starve later candidates in the same category.

## Unpublish hold

After upgrade, taking a published report offline places it on hold until someone explicitly republishes it. A citizen who withdraws a report through the privacy form also places it on hold, even if it has never been published. Deleting the report removes the hold.

There is no backfill for reports taken offline before the upgrade. They remain subject to the existing publisher rules. Staff can keep a never-published report offline by assigning it a non-publishable workflow status. Drupal Workspaces and direct SQL writes are outside the scope of the hold.

The hold list grows as reports are archived. The publisher reads the list once per run for all categories. The queue worker checks each report's hold again immediately before publication.

## Integration

This module works with:

- Mark-a-Spot service request workflow
- Taxonomy-based status management
- Drupal's cron system

## Technical Notes

- Uses a queue worker to process publishing operations
- Category-specific overrides via taxonomy term fields
- Implements safeguards against publishing manually unpublished content
