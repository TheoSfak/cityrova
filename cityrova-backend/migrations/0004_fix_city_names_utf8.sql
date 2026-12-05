-- Repairs city names damaged by an early migration-runner bug (byte 0x85 inside UTF-8 read as a line break).
UPDATE cities SET name = 'Ρέθυμνο' WHERE slug = 'rethymno';
