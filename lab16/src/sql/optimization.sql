CREATE EXTENSION IF NOT EXISTS pg_trgm;
CREATE INDEX IF NOT EXISTS idx16_events_title_trgm ON events USING gin(title gin_trgm_ops);
CREATE INDEX IF NOT EXISTS idx16_events_start ON events(starts_at, id DESC);
CREATE INDEX IF NOT EXISTS idx16_events_venue_start ON events(venue_id, starts_at, id DESC);
CREATE INDEX IF NOT EXISTS idx16_tokens_user ON auth_tokens(user_id);
CREATE INDEX IF NOT EXISTS idx16_reports_user ON report_requests(user_id);
CREATE INDEX IF NOT EXISTS idx16_ai_user ON ai_jobs(user_id);
