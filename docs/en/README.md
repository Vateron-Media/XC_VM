# XC_VM IPTV Panel

Documentation checked against XC_VM source commit
[`98cd2d7a36b64255b1cd72d5533e881750cfa48e`](https://github.com/Vateron-Media/XC_VM/commit/98cd2d7a36b64255b1cd72d5533e881750cfa48e).
That commit declares version **2.7.4**, but is 96 commits after the `2.7.4`
release tag. The published `latest` site follows release tags; check a running
panel's build before applying behavior documented from this newer source snapshot.

- [User Guides](administration/first-start.md) — install, first login, daily administration, backups, migration and troubleshooting.
- [Developer Docs](development/architecture.md) — project structure, request and stream flows, APIs, jobs, extensions and tests.

![Vateron Media Logo](https://avatars.githubusercontent.com/u/149707645?s=400&v=4)

A modern, open-source IPTV panel inspired by Xtream Codes. Lightweight, fast, and community-driven.

## Panel preview

![XC_VM dashboard with illustrative statistics](../_media/preview-dashboard.png)

The [repository README](https://github.com/Vateron-Media/XC_VM#panel-preview)
shows the Streams, EPG, Cluster Settings and Manage Servers screens. All captures
use illustrative data or hide operational details. Available controls depend on
the account's role and enabled features.

---

## What Is It?

**XC_VM** is a modern IPTV panel built on PHP, Nginx, FFmpeg, and MariaDB.

XC_VM helps you deploy a full IPTV infrastructure:

- Management of Live TV, Movies, and Series  
- Reseller and user management  
- Load Balancing  
- EPG and VOD system  
- Monitoring tools and API

💡 *Free, AGPL-3.0. A single-server panel needs no key; load balancers and the fanout
daemon need a free activation key — see [Licensing & Activation](info/licensing-and-activation.md).*

---

## Features

- 🚀 Modern IPTV panel architecture  
- 🔀 Built-in load balancer support  
- 🎥 Management of VOD and live streams  
- 🧩 API compatible with Xtream Codes  
- 🔐 Enhanced security fixes  
- 📦 Fast FFmpeg-based transcoding  
- 🌍 Multi-language documentation  
- 🧭 Simple and intuitive interface  
- 🛠 Modular extension system  

---

## Technologies

- **Nginx** — reverse proxy & web server  
- **PHP 8.3** — core backend  
- **MariaDB** — database  
- **Redis** — cache/session engine from the operating system security repository  
- **FFmpeg 8.0** — transcoding  
- **yt-dlp** — media acquiring  
- **Deno** — JavaScript runtime for yt-dlp (YouTube)  

See the [supported operating systems](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/README.md#-supported-operating-systems) for the current Ubuntu and Debian installation matrix.

---

## Community

XC_VM is a fully community-driven project.

- 💬 [Issues](https://github.com/Vateron-Media/XC_VM/issues)  
- ⭐ GitHub Stars: support the project by giving it a star  
- 🔧 Pull Requests: welcome  

If you want to contribute, read the:  
[Contributing Guide](https://github.com/Vateron-Media/XC_VM/blob/main/CONTRIBUTING.md)

---

## Installation

Follow [Install and first sign-in](administration/first-start.md) for the
supported systems, commands, credentials and initial browser setup.

---

## Disclaimer

> You are fully responsible for your own use of this software.
