# Create and check a subscriber line

**Role:** Administrator with `add_user` to create a line, `users` to list it,
and `edit_user` to change it later. **Prerequisite:** create the bouquets that
the subscriber should receive, and verify that the intended live stream is
online. Resellers use the separate [reseller workflow](reseller-system.md).

1. Open **User Lines → Add Line**. Enter **Username** and **Password**, or leave
   them blank for generated values. Set **Expiry** and **Max Connections**; a
   new line starts with one connection and an expiry about 30 days ahead.
2. In **Bouquets**, select the groups of channels and VOD this line may access.
   Review their order, then click **Add**.
3. Open **User Lines → Manage Lines**, search for the new line, and open it to
   confirm expiry, connection limit and bouquets. Share its playback details
   only with the intended subscriber.
4. If playback fails, check **Live Connections**, the stream's status and
   [Server Diagnostics](server-diagnostics.md) before changing restrictions.

The form submits to the line action; the list, add and edit pages have
different permission checks. [Menu gates](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Core/Module/CoreNavbarProvider.php#L108-L123),
[form defaults](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Public/Views/admin/line.php#L88-L132),
[edit gate](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Public/Controllers/Admin/LineController.php#L24-L37).
