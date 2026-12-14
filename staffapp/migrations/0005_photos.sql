-- Profile photos: the stored file's name (in storage/staff-files) on the staff record.
ALTER TABLE employees ADD COLUMN photo_name VARCHAR(100) NULL;
