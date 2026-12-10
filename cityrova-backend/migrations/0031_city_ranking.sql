-- City vs city ranking: each month's validated kilometres per city. The ranking first finds the cities
-- walked in a month across all cities (started_at), then adds up each city's own month (city_id, started_at).

ALTER TABLE walking_sessions
    ADD KEY idx_sessions_started (started_at),
    ADD KEY idx_sessions_city_time (city_id, started_at);
