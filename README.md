# HelzerX Broadcast System

Production integration suite for **HelzerX Hosting**, extending an existing **Pterodactyl Panel** with in-game announcements, automated maintenance countdowns, safe node reboot orchestration, and a dedicated Paper/Spigot/Purpur Minecraft plugin.

## Repository Components

1. **`packages/helzerx/broadcast/`** — Isolated Laravel module for Pterodactyl Panel:
   - Database migrations (`hx_*` tables) referencing Pterodactyl `servers`, `nodes`, `eggs`, `nests`, `users`.
   - Admin controllers (`BroadcastController`, `MaintenanceController`, `IntegrationController`) behind `AdminAuthenticate`.
   - Scoped Plugin REST & SSE API (`/api/helzerx/v1/plugin/*`) protected by HMAC-SHA256 + timestamp skew + Redis nonce replay cache.
   - Multi-game adapter engine (`MinecraftPluginAdapter`, `RustWebRconAdapter`, `SourceRconAdapter` for CS2/ARK, `FiveMHttpAdapter`, `WingsStdinFallbackAdapter`).
   - Automated maintenance & node reboot orchestrator with Redis locks, Wings graceful server drain, and UTC scheduling.
2. **`helzerx-minecraft-plugin/`** — Java 17 Gradle plugin (`HelzerXBroadcastPlugin`) for Paper, Spigot, Purpur, and Folia:
   - SSE primary stream + automatic HTTP polling fallback with exponential backoff + jitter.
   - Automatic `[From Hosting]` prefix enforcement, Adventure MiniMessage rendering, Title/Subtitle/ActionBar/Sound alerts, and LRU deduplication.
3. **`helzerx-sse-gateway/`** — High-concurrency Go SSE Edge Gateway offloading long-lived plugin streams from PHP-FPM via Redis.
4. **`helzerx-node-agent/`** — Hardened Go systemd daemon (`helzerx-node-agent.service`) enforcing mTLS + HMAC-SHA256 + local `node.id` UUID verification + idempotency markers before executing `systemctl reboot`.

## Deployment Checklist

### 1. Pterodactyl Panel Integration
1. Copy `packages/helzerx/broadcast` into `/var/www/pterodactyl/packages/helzerx/broadcast`.
2. Add the local path repository to Pterodactyl's `composer.json` and run `composer require helzerx/broadcast:@dev`.
3. Apply the minimal admin sidebar anchor patch:
   ```bash
   git apply packages/helzerx/broadcast/patches/admin-sidebar.patch
   ```
4. Run migrations and verify hooks:
   ```bash
   php artisan migrate
   php artisan helzerx:verify-hooks
   ```
5. Ensure Laravel Scheduler (`* * * * * php /var/www/pterodactyl/artisan schedule:run`) and Horizon/Queue workers (`--queue=helzerx-urgent,helzerx-broadcast,default`) are running.

### 2. SSE Edge Gateway (Recommended for >500 Servers)
```bash
cd helzerx-sse-gateway && go build -o /usr/local/bin/helzerx-sse-gateway .
```
Include `nginx-sse.conf` inside your Pterodactyl Nginx `server {}` block.

### 3. Host Node Reboot Agent (Per Node)
```bash
cd helzerx-node-agent && go build -o /usr/local/bin/helzerx-node-agent .
# Write exact Pterodactyl Node UUID to /etc/helzerx/node.id
# Configure HX_NODE_AGENT_SECRET & mTLS certs in /etc/helzerx/node-agent.env
systemctl enable --now helzerx-node-agent
```

### 4. Minecraft Plugin Build
```bash
cd helzerx-minecraft-plugin && ./gradlew build
# Output: build/libs/HelzerXBroadcastPlugin-1.0.0.jar
```
Drop into `plugins/` and configure `HX_KEY_ID` / `HX_SECRET` (or `plugins/HelzerXBroadcast/config.yml`) from **Admin Panel -> HelzerX Broadcast -> Integrations**.
