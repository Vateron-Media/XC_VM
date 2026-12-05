# Live streams and EPG

**Role:** Administrator with `add_stream` to create a channel, `streams` to manage it,
and `epg` to view, `add_epg` to add, or `epg_edit` to edit EPG sources. Resellers can view the
**TV Guide** and streams where their permissions allow; the source and stream
configuration steps below are Administrator actions.

## Add a live stream

**Prerequisites:** a reachable source URL and at least one streaming server.

1. Open **Streaming → Streams → Add Stream**. Enter **Stream Name** in **Details**.
2. In **Sources**, enter the source URL. Use **Add Row** for backup sources and put
   them in the intended order.
3. In **Servers**, place the stream under the server that should ingest it. A
   server left under **Offline** will not run the stream.
4. Select categories and bouquets if subscribers should find the channel through
   those collections. Click **Save**.
5. Open **Streaming → Streams → Manage Streams**. Find the new row, start the
   stream if it is stopped, and check its status and **Stream Errors** if it does
   not come online.

The form submits to `post.php?action=stream`; the stream list and edit form are
separate routes. The **EPG** tab is available for a normal single-channel stream,
not a bulk import. [Menu](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Core/Module/CoreNavbarProvider.php#L204-L225),
[form](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Public/Views/admin/stream.php#L69-L105),
[route](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Public/routes/admin.php#L250-L256).

## Add an XMLTV source

**Prerequisites:** a reachable XMLTV URL or file and `epg` plus `add_epg` permissions.

1. Open **Service Setup → EPG's**. The list shows each source's last update and
   channel count.
2. Click **Add EPG** in the top bar. The form opens at the `epg` route.
   Enter **EPG Name** and **Source**, then set **Days to Keep** and **Minute Offset**
   if the defaults of seven days and zero minutes do not fit. Click **Add**.

   ![Add EPG button above the source list](images/epg-add-action.png)
   ![Blank Add EPG form with retention and offset defaults](images/epg-add-form.png)

3. Return to **EPG's** and use **Force Reload** on the source. This starts a background
   import; wait for it to finish, then refresh the page and check **Last Updated**
   and **Channels** before assigning it to a stream.

This diagram answers what the reload action starts and when its result becomes visible:

```mermaid
sequenceDiagram
    actor Admin
    participant UI as EPG list page (PHP)
    participant AJAX as EpgAjaxController
    participant Job as cron:epg
    participant DB as EPG tables and cache
    Admin->>UI: Force Reload on one source
    UI->>AJAX: action=epg, sub=reload, epg_id
    AJAX->>Job: Start background process
    AJAX-->>UI: Start result
    Job->>Job: Wait for import lock
    Job->>DB: Import source and rebuild guides
    Admin->>UI: Refresh after job completes
    UI->>DB: Read Last Updated and Channels
```

The AJAX success response confirms that the job started; it does not mean the
guide is already rebuilt. [AJAX handler](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Public/Controllers/Admin/Ajax/EpgAjaxController.php#L36-L59), [job launcher and lock](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Domain/Epg/EpgReload.php#L9-L40), [import and cache generation](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Cli/CronJobs/EpgCronJob.php#L48-L113).

[Top-bar action](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Core/Util/Topbar.php#L126),
[permission gate](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Core/Auth/PageAuthorization.php#L153-L165),
[EPG list](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Public/Views/admin/epgs.php#L20-L67),
[form](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Public/Views/admin/epg.php#L25-L80).

## Assign guide entries to a channel

1. Open **Streaming → Streams → Manage Streams**, edit the channel and choose
   **EPG**.
2. Use **Search EPG** to select one or more exact entries. Their order sets
   priority; later entries fill uncovered time slots. Or use the single-source
   **EPG Source** and **EPG Channel ID** fields.
3. Click **Save**. Reopen the channel and check its guide under **TV Guide**.

For source merges and exact selection rules, see
[Combining EPG sources](../epg-merge.md). [EPG form fields](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Public/Views/admin/stream.php#L296-L345).
