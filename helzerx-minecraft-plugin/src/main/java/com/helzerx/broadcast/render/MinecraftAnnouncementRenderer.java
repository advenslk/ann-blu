package com.helzerx.broadcast.render;

import com.helzerx.broadcast.HelzerXBroadcastPlugin;
import com.helzerx.broadcast.model.AnnouncementPayload;
import net.kyori.adventure.audience.Audience;
import net.kyori.adventure.platform.bukkit.BukkitAudiences;
import net.kyori.adventure.text.Component;
import net.kyori.adventure.text.minimessage.MiniMessage;
import net.kyori.adventure.text.minimessage.tag.resolver.Placeholder;
import net.kyori.adventure.title.Title;
import org.bukkit.Bukkit;
import org.bukkit.Sound;
import org.bukkit.entity.Player;

import java.time.Duration;
import java.time.Instant;
import java.util.List;

public final class MinecraftAnnouncementRenderer {
    private final HelzerXBroadcastPlugin plugin;
    private final BukkitAudiences audiences;
    private final MiniMessage miniMessage;

    public MinecraftAnnouncementRenderer(HelzerXBroadcastPlugin plugin, BukkitAudiences audiences) {
        this.plugin = plugin;
        this.audiences = audiences;
        this.miniMessage = MiniMessage.miniMessage();
    }

    public int renderOnMainThread(AnnouncementPayload payload) {
        if (isExpired(payload.expires_at)) {
            return -1;
        }

        List<String> channels = payload.channels != null ? payload.channels : List.of("chat");
        String prefix = plugin.getConfig().getString("display.enforced-prefix", "[From Hosting]");
        String accent = (payload.branding != null && payload.branding.mini_color != null)
                ? payload.branding.mini_color
                : "gold";

        String rawChat = payload.content != null && payload.content.chat != null ? payload.content.chat : "";
        String bodyWithoutPrefix = rawChat.startsWith(prefix) ? rawChat.substring(prefix.length()).trim() : rawChat;

        Component chatComponent = miniMessage.deserialize(
                "<" + accent + "><bold><prefix></bold></" + accent + "> <white><msg></white>",
                Placeholder.unparsed("prefix", prefix),
                Placeholder.unparsed("msg", bodyWithoutPrefix)
        );

        Component titleComponent = (payload.content != null && payload.content.title != null && channels.contains("title"))
                ? miniMessage.deserialize("<" + accent + "><bold><t></bold></" + accent + ">",
                    Placeholder.unparsed("t", payload.content.title))
                : Component.empty();

        Component subtitleComponent = (payload.content != null && payload.content.subtitle != null && channels.contains("subtitle"))
                ? miniMessage.deserialize("<yellow><s></yellow>",
                    Placeholder.unparsed("s", payload.content.subtitle))
                : Component.empty();

        Component actionBarComponent = (payload.content != null && payload.content.action_bar != null && channels.contains("action_bar"))
                ? miniMessage.deserialize("<" + accent + "><ab></" + accent + ">",
                    Placeholder.unparsed("ab", payload.content.action_bar))
                : null;

        Title.Times times = Title.Times.times(
                Duration.ofMillis(plugin.getConfig().getInt("display.title-fade-in-ticks", 10) * 50L),
                Duration.ofMillis(plugin.getConfig().getInt("display.title-stay-ticks", 80) * 50L),
                Duration.ofMillis(plugin.getConfig().getInt("display.title-fade-out-ticks", 20) * 50L)
        );

        Sound sound = null;
        float vol = 1.0f;
        float pitch = 1.2f;
        if (channels.contains("sound") && payload.content != null && payload.content.sound != null) {
            sound = SoundMapper.resolve(payload.content.sound.key);
            vol = payload.content.sound.volume;
            pitch = payload.content.sound.pitch;
        }

        int deliveredCount = 0;
        for (Player player : Bukkit.getOnlinePlayers()) {
            if (!player.hasPermission("helzerx.broadcast.receive")) {
                continue;
            }
            Audience audience = audiences.player(player);

            if (channels.contains("chat")) {
                audience.sendMessage(chatComponent);
            }
            if (channels.contains("title") || channels.contains("subtitle")) {
                audience.showTitle(Title.title(titleComponent, subtitleComponent, times));
            }
            if (actionBarComponent != null) {
                audience.sendActionBar(actionBarComponent);
            }
            if (sound != null) {
                player.playSound(player.getLocation(), sound, vol, pitch);
            }
            deliveredCount++;
        }

        // Also mirror to server console for operator visibility
        Bukkit.getConsoleSender().sendMessage(prefix + " " + bodyWithoutPrefix);
        return deliveredCount;
    }

    private boolean isExpired(String expiresAtIso) {
        if (expiresAtIso == null || expiresAtIso.isEmpty()) {
            return false;
        }
        try {
            return Instant.parse(expiresAtIso).isBefore(Instant.now());
        } catch (Exception ignored) {
            return false;
        }
    }
}
