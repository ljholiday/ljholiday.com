-- Distinguishes essential fulfillment (replying to someone who already reached out) from
-- discretionary correspondence (agent-initiated outreach), so suspension can actually hold
-- the latter while the former still goes out. Mirrors tasks.category.
ALTER TABLE messages
    ADD COLUMN category ENUM('fulfillment', 'discretionary') NOT NULL DEFAULT 'fulfillment' AFTER direction;
