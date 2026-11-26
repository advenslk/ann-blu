package com.helzerx.broadcast;

import com.helzerx.broadcast.render.MinecraftAnnouncementRenderer;
import com.helzerx.broadcast.transport.TransportManager;
import net.kyori.adventure.platform.bukkit.BukkitAudiences;
import org.bukkit.Bukkit;
import org.bukkit.command.Command;
import org.bukkit.command.CommandSender;
import org.bukkit.plugin.java.JavaPlugin;

public final class HelzerXBroadcastPlugin extends JavaPlugin {
    private BukkitAudiences audiences;
    private MinecraftAnnouncementRenderer renderer;
    private TransportManager transportManager;

    @Override
    public void onEnable() {
        saveDefaultConfig();
        this.audiences = BukkitAudiences.create(this);
        this.renderer = new MinecraftAnnouncementRenderer(this, audiences);

        startTransport();
        getLogger().info("HelzerX Broadcast Plugin enabled.");
    }

    @Override
    public void onDisable() {
        if (transportManager != null) {
            transportManager.shutdown();
        }
        if (audiences != null) {
            audiences.close();
        }
    }

    private void startTransport() {
        String baseUrl = getConfig().getString("api.base-url", "");
        String keyId = resolveSetting("HX_KEY_ID", "auth.key-id");
        String secret = resolveSetting("HX_SECRET", "auth.secret");

        if (baseUrl.isEmpty() || keyId.isEmpty() || secret.isEmpty()) {
            getLogger().warning("HelzerX Broadcast credentials are not configured. Set auth.key-id and auth.secret in config.yml or HX_KEY_ID/HX_SECRET env vars.");
            return;
        }

        if (transportManager != null) {
            transportManager.shutdown();
        }

        transportManager = new TransportManager(this, baseUrl, keyId, secret);
        transportManager.start();
    }

    private String resolveSetting(String envKey, String configPath) {
        String env = System.getenv(envKey);
        if (env != null && !env.isBlank()) {
            return env.trim();
        }
        return getConfig().getString(configPath, "").trim();
    }

    public MinecraftAnnouncementRenderer getRenderer() {
        return renderer;
    }

    public void runOnMainThread(Runnable task) {
        try {
            // Folia-safe global region scheduler reflection check
            Object globalScheduler = Bukkit.class.getMethod("getGlobalRegionScheduler").invoke(null);
            globalScheduler.getClass()
                    .getMethod("execute", org.bukkit.plugin.Plugin.class, Runnable.class)
                    .invoke(globalScheduler, this, task);
        } catch (NoSuchMethodException e) {
            Bukkit.getScheduler().runTask(this, task);
        } catch (Exception e) {
            Bukkit.getScheduler().runTask(this, task);
        }
    }

    @Override
    public boolean onCommand(CommandSender sender, Command command, String label, String[] args) {
        if (!command.getName().equalsIgnoreCase("helzerxbroadcast")) {
            return false;
        }
        if (args.length > 0 && args[0].equalsIgnoreCase("reload")) {
            reloadConfig();
            startTransport();
            sender.sendMessage("[HelzerX] Reloaded config and reconnected broadcast transport.");
            return true;
        }
        String state = (transportManager != null && transportManager.isSseConnected())
                ? "SSE Connected"
                : "Polling / Disconnected";
        sender.sendMessage("[HelzerX] Status: " + state);
        return true;
    }
}
