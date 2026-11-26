package com.helzerx.broadcast.render;

import org.bukkit.Sound;

public final class SoundMapper {
    private SoundMapper() {}

    public static Sound resolve(String key) {
        if (key == null || key.isEmpty()) {
            return null;
        }
        return switch (key.toLowerCase()) {
            case "note_pling" -> safeSound("BLOCK_NOTE_BLOCK_PLING");
            case "orb_pickup" -> safeSound("ENTITY_EXPERIENCE_ORB_PICKUP");
            case "level_up" -> safeSound("ENTITY_PLAYER_LEVELUP");
            case "bell_use" -> safeSound("BLOCK_BELL_USE", "BLOCK_NOTE_BLOCK_BELL");
            case "note_bass" -> safeSound("BLOCK_NOTE_BLOCK_BASS");
            case "anvil_land" -> safeSound("BLOCK_ANVIL_LAND");
            case "wither_spawn" -> safeSound("ENTITY_WITHER_SPAWN");
            default -> safeSound(key.toUpperCase(), "BLOCK_NOTE_BLOCK_PLING");
        };
    }

    private static Sound safeSound(String... names) {
        for (String name : names) {
            try {
                return Sound.valueOf(name);
            } catch (IllegalArgumentException ignored) {
            }
        }
        return null;
    }
}
