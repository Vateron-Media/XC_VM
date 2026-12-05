# Install and first sign-in

**Role:** server operator for installation; Administrator for the web setup.
**Applies to:** the audited post-tag 2.7.4 source snapshot on a fresh MAIN server.
The install command below fetches the latest stable release, which can differ
from that snapshot; check its panel version and available settings before using
snapshot-specific steps. For an existing installation, use
the [migration guide](../info/migration_guide.md) or [update guide](server-update.md).

## Before you start

- Use a supported Ubuntu or Debian release listed in the [project installation table](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/README.md#-supported-operating-systems).
- Have root access and the server's intended public address and broadcast port.
- Keep the server dedicated to XC_VM: the installer configures MariaDB, Nginx, PHP and system services.

## Install MAIN

On a clean Ubuntu or Debian MAIN server, download the latest stable release and
run its installer:

```bash
sudo apt update && sudo apt full-upgrade -y
sudo apt install -y curl wget python3 unzip
latest_version=$(curl -fsSL https://api.github.com/repos/Vateron-Media/XC_VM/releases/latest | grep -m1 '"tag_name":' | cut -d '"' -f 4)
wget "https://github.com/Vateron-Media/XC_VM/releases/download/${latest_version}/XC_VM.zip"
unzip XC_VM.zip
sudo python3 install
```

These are the project's [stable installation commands](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/README.md#-quick-install).
The installer prints **Panel address** and saves the **Admin Access Code** in its
root-only `credentials.txt` and in `/root/credentials.txt`. Protect those files;
they also contain database credentials. The access code is part of the panel
URL, not a login password. [Installer source](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/install#L2436-L2468)

## Finish setup in the browser

1. Open the printed panel address with the Admin Access Code appended to the path. On a new panel this opens **Setup**.
2. Create the first Administrator account. Its username and password must each have at least eight characters. Choose the panel language, time zone and name on the same form.
3. Submit the form. A successful first setup signs you in and opens **Dashboard** (or **Access Codes** when using the setup access code). [Setup handler](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Public/Views/admin/setup.php#L31-L120)
4. Open **Settings → Info** to check the panel version and the loaded `xcvm_core` version. For a single-server setup, [add a sample live stream](streams-and-epg.md), verify it, and then [create a test line](lines.md) before adding viewers or load balancers.

The installer attempts to enable the Cluster API and MAIN data plane when the extension supports them; failure to do so does not stop installation. Check the actual state under **Settings → Cluster** before following the [load-balancer guide](main-lb-cluster.md). [Installer startup](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/install#L2497-L2508)

## Single-server delivery without Fanout or Cluster API

**Role:** Administrator with permission to edit Settings. **Prerequisite:** no API-only load balancer depends on this MAIN.
The example screenshots show the controls before switching them off; no server or account data is shown.

1. Under **Settings → Cluster**, set **New Node Mode** to `legacy` and switch **Enable LB API** off.

   ![New Node Mode selector set to legacy](images/new-node-mode.png)
   ![Enable LB API switch and Cluster API Port field](images/cluster-api-switch.png)

2. Under **Settings → Streaming**, switch **Fanout Delivery** off, then save the settings form.

   ![Fanout Delivery switch](images/fanout-delivery-switch.png)

3. Reopen both tabs and verify the switches are off. Live streams now use the earlier PHP and disk delivery paths; on other nodes the daemon switch is applied by the root cron within about a minute. [Fanout behavior](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Streaming/Fanout/FanoutMode.php#L8-L26)

If the save reports **API mode for new nodes needs the cluster API on**, `New Node Mode` is still `api` or `serve_only`: select `legacy` and save both changes together. The settings handler rejects the entire save when a cluster setting fails validation. Record the full error before changing any other field. [Validation](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Core/Cluster/ClusterSettings.php#L178-L187), [save handler](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Domain/Server/SettingsService.php#L314-L320)

This diagram answers what happens when an Administrator saves those switches:

```mermaid
sequenceDiagram
    actor Admin
    participant UI as Settings form
    participant Save as SettingsService
    participant DB as settings table
    participant Local as MAIN FanoutMode
    participant Cron as Other nodes root cron
    Admin->>UI: Save Cluster and Streaming settings
    UI->>Save: post.php?action=settings
    Save->>Save: Validate Cluster settings
    alt New Node Mode requires disabled API
        Save-->>UI: Error and no settings saved
    else Valid combination
        Save->>DB: Store settings
        Save->>Local: Apply Fanout switch now
        Save-->>UI: Success
        Cron->>DB: Read saved Fanout setting
        Cron->>Cron: Apply switch on its node
    end
```

[Form submit](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Public/Views/admin/settings.php#L3346), [settings handler](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Public/Views/admin/post.php#L1972-L1978), [save and local apply](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Domain/Server/SettingsService.php#L305-L390), [node cron](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Cli/CronJobs/RootSignalsCronJob.php#L956-L963).
