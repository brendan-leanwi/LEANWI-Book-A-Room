<?php
namespace LEANWI_Book_A_Room;

add_action('wp_ajax_leanwi_get_available_days', __NAMESPACE__ . '\\leanwi_get_available_days');
add_action('wp_ajax_nopriv_leanwi_get_available_days', __NAMESPACE__ . '\\leanwi_get_available_days');

function leanwi_get_available_days() {
    // Get venue_id from the query string and sanitize it
    if (!isset($_GET['venue_id']) || empty($_GET['venue_id'])) {
        // Return error response
        wp_send_json_error(['message' => 'Error: venue_id is required.(get_available_days)']);
    }

    // Sanitize and validate venue_id
    $venue_id = intval($_GET['venue_id']);
    //$selected_date = isset($_GET['date']) ? sanitize_text_field($_GET['date']) : date('Y-m-d'); // Default to today if not provided

    // Validate venue_id and date format
    if ($venue_id <= 0){// || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $selected_date)) {
       wp_send_json_error(['message' => 'Error: invalid venue_id']);
    }

    global $wpdb; // Access the global $wpdb object

    // Fetch available days from the database
    $table_name = $wpdb->prefix . 'leanwi_booking_venue_hours'; // Add the table prefix

    // Limit closure expansion to the displayed month, including cross-year ranges.
    $year = isset($_GET['year']) ? intval($_GET['year']) : intval(date('Y'));
    $month = isset($_GET['month']) ? intval($_GET['month']) : intval(date('n'));
    if (!checkdate($month, 1, $year)) {
        wp_send_json_error(['message' => 'Error: invalid calendar month']);
    }
    $first_day = new \DateTime(sprintf('%04d-%02d-01', $year, $month));
    $last_day = (clone $first_day)->modify('last day of this month');

    $closures = $wpdb->get_results($wpdb->prepare("
        SELECT start_date, end_date, start_time, end_time
        FROM {$wpdb->prefix}leanwi_booking_venue_closings
        WHERE start_date <= %s AND end_date >= %s
        AND (venue_id = %d OR venue_id = -1)
    ", $last_day->format('Y-m-d'), $first_day->format('Y-m-d'), $venue_id), ARRAY_A);

    $sql = $wpdb->prepare("SELECT day_of_week, open_time, close_time, start_date, end_date FROM $table_name WHERE venue_id = %d", $venue_id);
    $venue_hours = $wpdb->get_results($sql, ARRAY_A);
    $available_days = [];
    foreach ($venue_hours as $hours) {
        $available_days[] = array_intersect_key($hours, array_flip(['day_of_week', 'open_time', 'close_time']));
    }

    // A day is closed when closures leave no complete bookable slot during its hours.
    // This also handles partial-day closures that together cover all opening hours.
    $days_closed = [];
    $minutes_interval = max(1, intval(get_option('leanwi_minutes_interval', 30)));
    $interval = new \DateInterval("PT{$minutes_interval}M");
    for ($date = clone $first_day; $date <= $last_day; $date->modify('+1 day')) {
        $date_string = $date->format('Y-m-d');
        $month_day = $date->format('m-d');
        foreach ($venue_hours as $hours) {
            $season_start = substr($hours['start_date'], 5);
            $season_end = substr($hours['end_date'], 5);
            $in_season = $season_start <= $season_end
                ? ($month_day >= $season_start && $month_day <= $season_end)
                : ($month_day >= $season_start || $month_day <= $season_end);
            if ($hours['day_of_week'] !== $date->format('l') || !$in_season) {
                continue;
            }

            $slot_start = new \DateTime("{$date_string} {$hours['open_time']}");
            $closing_time = new \DateTime("{$date_string} {$hours['close_time']}");
            $has_slot = false;
            $has_open_slot = false;
            while ($slot_start < $closing_time) {
                $has_slot = true;
                $slot_end = (clone $slot_start)->add($interval);
                $is_closed = false;
                foreach ($closures as $closure) {
                    $closure_start = new \DateTime($closure['start_date'] . ' ' . $closure['start_time']);
                    $closure_end = new \DateTime($closure['end_date'] . ' ' . $closure['end_time']);
                    if ($slot_start < $closure_end && $slot_end > $closure_start) {
                        $is_closed = true;
                        break;
                    }
                }
                if (!$is_closed) {
                    $has_open_slot = true;
                    break;
                }
                $slot_start->add($interval);
            }
            if ($has_slot && !$has_open_slot) {
                $days_closed[] = $date_string;
            }
            // Match the first applicable hours record used by get-available-times.php.
            break;
        }
    }

    // Escape output data for additional security
    foreach ($available_days as &$day) {
        $day['day_of_week'] = esc_html($day['day_of_week']);
        $day['open_time'] = esc_html($day['open_time']);
        $day['close_time'] = esc_html($day['close_time']);
    }

    // Return data as JSON
    wp_send_json_success([
        'available_days' => $available_days,
        'closure_dates' => $days_closed
    ]);

}
?>
