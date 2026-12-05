-- Keep custom scan roots; expand only the former default to all of /home.
ALTER TABLE `settings` ALTER COLUMN `lb_scan_roots` SET DEFAULT '["/home","/mnt","/media"]';
UPDATE `settings` SET `lb_scan_roots` = '["/home","/mnt","/media"]'
  WHERE `lb_scan_roots` = '["/home/xc_vm/content","/mnt","/media"]';
