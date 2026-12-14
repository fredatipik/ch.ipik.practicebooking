<?php
namespace CRM\Booking\Cron;

use CRM\Booking\BAO\Appointment;
use CRM\Booking\Service\NotificationService;
use CRM\Booking\Utils;

/**
 * ReminderJob — rappels email aux patients, et demandes de validation des
 * séances passées aux intervenant·es (à appeler par cron).
 *
 * Usage via WP-CLI :
 *   wp eval 'CRM\Booking\Cron\ReminderJob::run();' --path=/var/www/html
 *
 * Ou via CiviCRM scheduled job (Admin → Scheduled Jobs → Add Job)
 *   Class : CRM_Booking_Cron_ReminderJob
 *   Method : run
 */
class ReminderJob {

  public static function run(): void {
    $hoursBeforeStr = Utils::getSetting('reminder_hours_before', 24);
    $hoursBefore    = (int) $hoursBeforeStr;

    // Fenêtre : RDV dont le début est dans [hoursBeforeStr-1h .. hoursBeforeStr+1h]
    $from = (new \DateTime())->modify("+{$hoursBefore} hours")->modify('-30 minutes')->format('Y-m-d H:i:s');
    $to   = (new \DateTime())->modify("+{$hoursBefore} hours")->modify('+30 minutes')->format('Y-m-d H:i:s');

    $dao = \CRM_Core_DAO::executeQuery(
      "SELECT a.*,
              at.label AS type_label,
              at.duration_minutes,
              c.display_name AS contact_name,
              e.email AS contact_email,
              t_contact.display_name AS therapist_name,
              l.name AS location_name,
              l.address AS location_address
       FROM civicrm_booking_appointment a
       JOIN civicrm_booking_appointment_type at ON at.id = a.appointment_type_id
       JOIN civicrm_contact c ON c.id = a.contact_id
       JOIN civicrm_booking_therapist t ON t.id = a.therapist_id
       JOIN civicrm_contact t_contact ON t_contact.id = t.contact_id
       LEFT JOIN civicrm_booking_location l ON l.id = a.location_id
       LEFT JOIN civicrm_email e ON e.contact_id = c.id AND e.is_primary = 1
       WHERE a.status = 'confirmed'
         AND a.start_datetime BETWEEN %1 AND %2",
      [
        1 => [$from, 'String'],
        2 => [$to, 'String'],
      ]
    );

    $notifier = new NotificationService();
    $sent = 0;

    while ($dao->fetch()) {
      $appointment = $dao->toArray();
      if (!empty($appointment['contact_email'])) {
        $notifier->sendReminder($appointment);
        $sent++;
      }
    }

    \Civi::log()->info("[ch.ipik.practicebooking] ReminderJob : {$sent} rappel(s) envoyé(s).");

    self::remindUnvalidated($notifier);
  }

  /**
   * Demander aux intervenant·es de valider les séances passées restées
   * « confirmées ». Un seul rappel par rendez-vous, quelques jours après la
   * séance (réglage « validation_reminder_days », 0 = désactivé).
   *
   * Seules les séances des 60 derniers jours sont considérées : à la première
   * activation, un ancien arriéré ne déclenche pas une avalanche d'e-mails.
   */
  private static function remindUnvalidated(NotificationService $notifier): void {
    $days = (int) Utils::getSetting('validation_reminder_days', 3);
    if ($days <= 0) return;

    $limit  = (new \DateTime())->modify("-{$days} days")->format('Y-m-d H:i:s');
    $oldest = (new \DateTime())->modify('-60 days')->format('Y-m-d H:i:s');

    $dao = \CRM_Core_DAO::executeQuery(
      "SELECT a.*,
              at.label AS type_label,
              at.duration_minutes,
              c.display_name AS contact_name,
              t.contact_id AS therapist_contact_id,
              t_contact.display_name AS therapist_name
       FROM civicrm_booking_appointment a
       JOIN civicrm_booking_appointment_type at ON at.id = a.appointment_type_id
       JOIN civicrm_contact c ON c.id = a.contact_id
       JOIN civicrm_booking_therapist t ON t.id = a.therapist_id
       JOIN civicrm_contact t_contact ON t_contact.id = t.contact_id
       WHERE a.status = 'confirmed'
         AND a.validation_reminder_sent_at IS NULL
         AND a.end_datetime <= %1
         AND a.end_datetime >= %2",
      [
        1 => [$limit, 'String'],
        2 => [$oldest, 'String'],
      ]
    );

    $sent = 0;
    while ($dao->fetch()) {
      $appointment = $dao->toArray();
      if ($notifier->sendValidationReminder($appointment)) {
        \CRM_Core_DAO::executeQuery(
          'UPDATE civicrm_booking_appointment SET validation_reminder_sent_at = NOW() WHERE id = %1',
          [1 => [(int) $appointment['id'], 'Integer']]
        );
        $sent++;
      }
    }

    \Civi::log()->info("[ch.ipik.practicebooking] ReminderJob : {$sent} demande(s) de validation envoyée(s).");
  }
}
