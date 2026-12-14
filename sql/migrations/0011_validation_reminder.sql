-- @skipIfColumnExists civicrm_booking_appointment validation_reminder_sent_at
ALTER TABLE `civicrm_booking_appointment`
  ADD COLUMN `validation_reminder_sent_at` datetime DEFAULT NULL
  COMMENT 'Date du rappel envoye a lintervenant pour valider la seance'
