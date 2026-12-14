-- Messages: replies, forwarding, and "delivered" ticks (read ticks use last_read_id).
ALTER TABLE messages ADD COLUMN reply_to_id INTEGER NULL;
ALTER TABLE messages ADD COLUMN forwarded INTEGER NOT NULL DEFAULT 0;
-- The newest message that reached this person's app (shown as two grey ticks to the sender).
ALTER TABLE conversation_members ADD COLUMN last_delivered_id INTEGER NOT NULL DEFAULT 0;
