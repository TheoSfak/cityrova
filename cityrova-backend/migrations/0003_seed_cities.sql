-- Reference data (not demo data): launch cities in Greece. City centre coordinates are public landmarks.

INSERT INTO cities (slug, name, name_en, country_code, timezone, center_lat, center_lng, is_active, created_at) VALUES
('heraklion',    'Ηράκλειο',    'Heraklion',    'GR', 'Europe/Athens', 35.3387, 25.1442, 1, UTC_TIMESTAMP()),
('athens',       'Αθήνα',       'Athens',       'GR', 'Europe/Athens', 37.9755, 23.7348, 1, UTC_TIMESTAMP()),
('thessaloniki', 'Θεσσαλονίκη', 'Thessaloniki', 'GR', 'Europe/Athens', 40.6327, 22.9408, 1, UTC_TIMESTAMP()),
('patra',        'Πάτρα',       'Patras',       'GR', 'Europe/Athens', 38.2466, 21.7346, 1, UTC_TIMESTAMP()),
('chania',       'Χανιά',       'Chania',       'GR', 'Europe/Athens', 35.5138, 24.0180, 1, UTC_TIMESTAMP()),
('rethymno',     'Ρέθυμνο',     'Rethymno',     'GR', 'Europe/Athens', 35.3693, 24.4737, 1, UTC_TIMESTAMP()),
('larisa',       'Λάρισα',      'Larissa',      'GR', 'Europe/Athens', 39.6390, 22.4191, 1, UTC_TIMESTAMP()),
('volos',        'Βόλος',       'Volos',        'GR', 'Europe/Athens', 39.3622, 22.9420, 1, UTC_TIMESTAMP()),
('ioannina',     'Ιωάννινα',    'Ioannina',     'GR', 'Europe/Athens', 39.6650, 20.8537, 1, UTC_TIMESTAMP()),
('kalamata',     'Καλαμάτα',    'Kalamata',     'GR', 'Europe/Athens', 37.0389, 22.1142, 1, UTC_TIMESTAMP());
