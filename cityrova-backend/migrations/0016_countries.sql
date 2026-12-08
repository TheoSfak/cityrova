-- Europe-wide launch: a country is chosen first, then a city.
-- Reference data (not demo data): the EU 27, the EEA (Iceland, Liechtenstein, Norway), Switzerland and
-- the United Kingdom. `name` is the Greek name (as cities.name is), `name_en` the English one.

CREATE TABLE countries (
    code CHAR(2) NOT NULL,
    name VARCHAR(80) NOT NULL,
    name_en VARCHAR(80) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (code),
    KEY idx_countries_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO countries (code, name, name_en) VALUES
('AT', 'Αυστρία', 'Austria'),
('BE', 'Βέλγιο', 'Belgium'),
('BG', 'Βουλγαρία', 'Bulgaria'),
('CH', 'Ελβετία', 'Switzerland'),
('CY', 'Κύπρος', 'Cyprus'),
('CZ', 'Τσεχία', 'Czechia'),
('DE', 'Γερμανία', 'Germany'),
('DK', 'Δανία', 'Denmark'),
('EE', 'Εσθονία', 'Estonia'),
('ES', 'Ισπανία', 'Spain'),
('FI', 'Φινλανδία', 'Finland'),
('FR', 'Γαλλία', 'France'),
('GB', 'Ηνωμένο Βασίλειο', 'United Kingdom'),
('GR', 'Ελλάδα', 'Greece'),
('HR', 'Κροατία', 'Croatia'),
('HU', 'Ουγγαρία', 'Hungary'),
('IE', 'Ιρλανδία', 'Ireland'),
('IS', 'Ισλανδία', 'Iceland'),
('IT', 'Ιταλία', 'Italy'),
('LI', 'Λιχτενστάιν', 'Liechtenstein'),
('LT', 'Λιθουανία', 'Lithuania'),
('LU', 'Λουξεμβούργο', 'Luxembourg'),
('LV', 'Λετονία', 'Latvia'),
('MT', 'Μάλτα', 'Malta'),
('NL', 'Ολλανδία', 'Netherlands'),
('NO', 'Νορβηγία', 'Norway'),
('PL', 'Πολωνία', 'Poland'),
('PT', 'Πορτογαλία', 'Portugal'),
('RO', 'Ρουμανία', 'Romania'),
('SE', 'Σουηδία', 'Sweden'),
('SI', 'Σλοβενία', 'Slovenia'),
('SK', 'Σλοβακία', 'Slovakia');

-- GeoNames id (for re-imports) and population (largest cities first in a country's list).
ALTER TABLE cities
    ADD COLUMN geoname_id INT UNSIGNED NULL AFTER id,
    ADD COLUMN population INT UNSIGNED NULL AFTER center_lng,
    ADD UNIQUE KEY uq_cities_geoname (geoname_id),
    ADD KEY idx_cities_country (country_code, is_active, population),
    ADD CONSTRAINT fk_cities_country FOREIGN KEY (country_code) REFERENCES countries (code);
