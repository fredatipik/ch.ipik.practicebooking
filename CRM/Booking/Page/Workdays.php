<?php
namespace CRM\Booking\Page;

use CRM\Booking\BAO\Location;
use CRM\Booking\BAO\Therapist;
use CRM\Booking\BAO\Workday;
use CRM\Booking\Utils;

/**
 * Page Workdays — calendrier de sélection des journées travaillées.
 *
 * Affiche six mois à la fois. Chaque jour se coche ou se décoche d'un clic ;
 * les horaires et le local se règlent dans un panneau latéral. Destiné aux
 * équipes dont les disponibilités varient d'une semaine à l'autre.
 */
class Workdays extends \CRM_Core_Page {

  private const MONTHS_SHOWN = 6;

  public function run(): void {
    \CRM_Core_Permission::check('access booking')
      || \CRM_Core_Error::statusBounce(ts('Accès refusé.'));

    $therapistId = (int) \CRM_Utils_Request::retrieve('therapist_id', 'Positive', $this, TRUE);
    $therapist   = Therapist::getById($therapistId);
    if (!$therapist) {
      \CRM_Core_Error::statusBounce(ts('Intervenant·e introuvable.'));
    }

    \CRM_Utils_System::setTitle(
      ts('Jours de travail — %1', [1 => $therapist['display_name']])
    );
    Utils::setBreadCrumb([[
      'title' => ts('Intervenant·es'),
      'url'   => \CRM_Utils_System::url('civicrm/booking/therapists', 'reset=1'),
    ]]);

    self::assignCalendar($this, $therapist, 'civicrm/booking/workdays', [
      'therapist_id' => $therapistId,
    ]);

    parent::run();
  }

  /**
   * Préparer les variables du calendrier. Utilisé par cette page et par la
   * page Agenda, qui l'affiche directement.
   *
   * @param string $route        Route sur laquelle pointent « six mois avant/après ».
   * @param array  $routeParams  Paramètres à conserver dans ces liens.
   */
  public static function assignCalendar(\CRM_Core_Page $page, array $therapist, string $route, array $routeParams): void {
    $therapistId = (int) $therapist['id'];
    $contactId   = (int) $therapist['contact_id'];

    // Point de départ : premier jour du mois demandé, ou du mois courant
    $offset = (int) \CRM_Utils_Request::retrieve('offset', 'Integer', $page, FALSE, 0);
    $start  = (new \DateTime('first day of this month'))
      ->modify(sprintf('%+d months', $offset * self::MONTHS_SHOWN));
    $end    = (clone $start)->modify('+' . self::MONTHS_SHOWN . ' months')->modify('-1 day');

    $workdays = Workday::getRange($therapistId, $start->format('Y-m-d'), $end->format('Y-m-d'));

    $page->assign('therapist',  $therapist);
    $page->assign('contactId',  $contactId);
    $page->assign('wdMonths',   self::buildMonths($start, $workdays));
    $page->assign('wdLocations', Location::getAll());
    $page->assign('workdays',   $workdays);

    // Réglages du panneau : repris de l'URL quand on change de période, sinon
    // valeurs par défaut (local habituel de l'intervenant·e).
    $timeOk = static fn($v) => is_string($v) && preg_match('/^\d{2}:\d{2}$/', $v);
    $reqStart = $_GET['wd_start'] ?? NULL;
    $reqEnd   = $_GET['wd_end'] ?? NULL;
    $knownLocations = array_map(static fn($l) => (string) $l['id'], Location::getAll());
    if (isset($_GET['wd_location']) && ($_GET['wd_location'] === '' || in_array((string) $_GET['wd_location'], $knownLocations, TRUE))) {
      $selectedLocation = (string) $_GET['wd_location'];
    }
    else {
      $selectedLocation = !empty($therapist['default_location_id']) ? (string) $therapist['default_location_id'] : '';
    }
    $page->assign('selectedLocation', $selectedLocation);
    $page->assign('wdDefaults', [
      'start' => $timeOk($reqStart) ? $reqStart : Utils::getSetting('default_start_time', '09:00'),
      'end'   => $timeOk($reqEnd) ? $reqEnd : Utils::getSetting('default_end_time', '17:00'),
    ]);

    $page->assign('prevURL', \CRM_Utils_System::url($route, [
      'offset' => $offset - 1, 'reset' => 1,
    ] + $routeParams));
    $page->assign('nextURL', \CRM_Utils_System::url($route, [
      'offset' => $offset + 1, 'reset' => 1,
    ] + $routeParams));
    $page->assign('saveURL', \CRM_Utils_System::url('civicrm/booking/workdays/save'));
    $page->assign('agendaURL', \CRM_Utils_System::url('civicrm/booking/therapist-agenda', [
      'cid' => $contactId, 'reset' => 1,
    ]));
    $page->assign('periodLabel', self::formatPeriod($start, $end));
  }

  // -------------------------------------------------------------------------

  /**
   * Construire la grille des six mois affichés.
   */
  private static function buildMonths(\DateTime $start, array $workdays): array {
    $monthNames = ['', 'Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin',
                   'Juillet', 'Août', 'Septembre', 'Octobre', 'Novembre', 'Décembre'];
    $today  = date('Y-m-d');
    $months = [];

    for ($m = 0; $m < self::MONTHS_SHOWN; $m++) {
      $monthStart = (clone $start)->modify("+{$m} months");
      $daysInMonth = (int) $monthStart->format('t');

      // Décalage pour que la semaine commence le lundi
      $cells = array_fill(0, ((int) $monthStart->format('N')) - 1, NULL);

      for ($d = 1; $d <= $daysInMonth; $d++) {
        $date    = $monthStart->format('Y-m-') . sprintf('%02d', $d);
        $workday = $workdays[$date] ?? NULL;

        $cells[] = [
          'day'      => $d,
          'date'     => $date,
          'is_past'  => $date < $today,
          'is_today' => $date === $today,
          'selected' => $workday !== NULL,
          'start'    => $workday ? substr($workday['start_time'], 0, 5) : '',
          'end'      => $workday ? substr($workday['end_time'], 0, 5) : '',
          'location' => $workday['location_id'] ?? '',
          'color'    => $workday['location_color'] ?? '',
        ];
      }

      $months[] = [
        'label' => $monthNames[(int) $monthStart->format('n')] . ' ' . $monthStart->format('Y'),
        'cells' => $cells,
      ];
    }

    return $months;
  }

  private static function formatPeriod(\DateTime $start, \DateTime $end): string {
    $names = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin',
              'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
    return sprintf(
      '%s %s – %s %s',
      $names[(int) $start->format('n')], $start->format('Y'),
      $names[(int) $end->format('n')],   $end->format('Y')
    );
  }
}
