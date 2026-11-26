package com.helzerx.broadcast.model;

import java.util.List;

public class AnnouncementPayload {
    public String delivery_uuid;
    public long announcement_id;
    public String type;
    public String priority;
    public Branding branding;
    public Content content;
    public List<String> channels;
    public String issued_at;
    public String expires_at;

    public static class Branding {
        public String company;
        public String prefix;
        public String color;
        public String mini_color;
    }

    public static class Content {
        public String title;
        public String subtitle;
        public String chat;
        public String action_bar;
        public SoundSpec sound;
    }

    public static class SoundSpec {
        public String key;
        public float volume = 1.0f;
        public float pitch = 1.2f;
    }
}
