# Local setup for contributors

One command gives you a full WordPress site with this plugin running, using the free @wordpress/env tool (Docker required).

```bash
npm install && npx wp-env start
```

WordPress is ready at localhost:8888 (admin: `admin` / `password`). The plugin is already active.

## Step by step

1. Install Docker Desktop (free) and Node.js 20 or later. Both are free.
2. Clone this repo and open a terminal in it.
3. Run `npm install` once, then `npx wp-env start`.
4. Open localhost:8888/wp-admin and log in with `admin` / `password`.
5. Go to **Donations > Settings**, enter a test UPI ID, and add the **Donate form** block to any page.

## Everyday commands

| Command | What it does |
|---|---|
| `npx wp-env start` | Start the site |
| `npx wp-env stop` | Stop the site |
| `npx wp-env clean all` | Reset to a fresh site |

Your edits to the plugin files show up right away; there is no build step. PHP 7.4 or later is what we support, so please avoid newer-only syntax.
