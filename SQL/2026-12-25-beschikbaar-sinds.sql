ALTER TABLE activiteit_deelnemers
    ADD COLUMN beschikbaar_sinds DATETIME NULL AFTER status;

ALTER TABLE deelnemers
    ADD COLUMN beschikbaarheid_gewijzigd_op DATETIME NULL;
