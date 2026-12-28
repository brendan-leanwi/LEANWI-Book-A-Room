<?php
namespace LEANWI_Book_A_Room;

add_action('wp_ajax_leanwi_submit_booking', __NAMESPACE__ . '\\leanwi_submit_booking');
add_action('wp_ajax_nopriv_leanwi_submit_booking', __NAMESPACE__ . '\\leanwi_submit_booking');

function leanwi_submit_booking() {

    global $wpdb; // Access the global $wpdb object

    $success = true;
    $errorMessage = '';

    // verify the nonce before processing the rest of the form data
    if (!isset($_POST['submit_booking_nonce']) || !wp_verify_nonce($_POST['submit_booking_nonce'], 'submit_booking_action')) {
        $success = false;
        $errorMessage = 'Nonce verification failed.';
    }

    if(get_option('leanwi_enable_recaptcha') === 'yes')
    {
        if (isset($_POST['g-recaptcha-response'])) {
            $recaptchaSecret = get_option('leanwi_recaptcha_secret_key', '');
            $response = $_POST['g-recaptcha-response'];
            
            // Make a request to the Google reCAPTCHA API to verify the token
            $remoteIp = $_SERVER['REMOTE_ADDR'];
            $recaptchaResponse = file_get_contents("https://www.google.com/recaptcha/api/siteverify?secret=$recaptchaSecret&response=$response&remoteip=$remoteIp");
            $recaptchaData = json_decode($recaptchaResponse);

            // Check if the reCAPTCHA is valid
            if (!$recaptchaData->success || $recaptchaData->score < 0.5) { // reCaptcha score
                $success = false;
                $errorMessage = 'reCAPTCHA verification unsuccessful. Please try again.';
            }
        } else {
            $success = false;
            $errorMessage = 'reCAPTCHA response is missing.';
        }
    }

    // Sanitize incoming POST data
    $isBookingStaff = isset($_POST['is_booking_staff']) && $_POST['is_booking_staff'] === 'true';
    $day = sanitize_text_field($_POST['day']);

    $name = sanitize_text_field($_POST['name']);
    $name = wp_unslash($name); // Remove unnecessary escaping

    $organization = sanitize_text_field($_POST['organization']);
    $organization = wp_unslash($organization); // Remove unnecessary escaping

    $email = sanitize_email($_POST['email']);
    $phone = sanitize_text_field($_POST['phone']);

    $physical_address = sanitize_text_field($_POST['physical_address']);
    $physical_address = wp_unslash($physical_address); // Remove unnecessary escaping

    $participants = isset($_POST['participants']) ? intval($_POST['participants']) : 0;

    //$notes = sanitize_textarea_field($_POST['notes']);
    $notes = sanitize_textarea_field($_POST['notes']);
    $notes = wp_unslash($notes); // Remove unnecessary escaping from the notes field

    $category = isset($_POST['category']) ? intval($_POST['category']) : 0;
    $audience = isset($_POST['audience']) ? intval($_POST['audience']) : 0;
    $venue_id = isset($_POST['venue_id']) ? intval($_POST['venue_id']) : 0;
    $recurrence_id = isset($_POST['recurrence_id']) ? intval($_POST['recurrence_id']) : 0;

    $updated_by_staff_only = isset($_POST['updated_by_staff_only']) ? intval($_POST['updated_by_staff_only']) : 0;

    $use_business_days_only = isset($_POST['use_business_days_only']) && $_POST['use_business_days_only'] == 1;
    $days_before_booking = isset($_POST['days_before_booking']) ? intval($_POST['days_before_booking']) : 0;
    $venue_admin_email = sanitize_email($_POST['venue_admin_email']);

    // Get the start and end time directly from the POST data
    $start_time = sanitize_text_field($_POST['start_time']); // Passed from the form
    $end_time = sanitize_text_field($_POST['end_time']); // Passed from the form
    $current_time = sanitize_text_field($_POST['current_time']); // Passed from the form

    if (!$current_time || !strtotime($current_time) || !$end_time || !strtotime($end_time) || !$start_time || !strtotime($start_time)) {
        $success = false;
        $errorMessage = 'Invalid time format for all or either start, end and current times.';
    }

    $minutes_interval = isset($_POST['minutes_interval']) && is_numeric($_POST['minutes_interval']) ? intval($_POST['minutes_interval']) : 30;


    // Create a DateTime object for the end time and add the minutes_interval
    $endDateTime = new \DateTime($end_time);
    $endDateTime->modify("+$minutes_interval minutes");
    $adjusted_end_time = $endDateTime->format('Y-m-d H:i:s'); // Format the adjusted end time as 'YYYY-MM-DD HH:MM:SS'

    $admin_email_address = isset($_POST['admin_email_address']) ? sanitize_email($_POST['admin_email_address']) : '';
    $send_admin_email = isset($_POST['send_admin_email']) ? sanitize_text_field($_POST['send_admin_email']) : 'no';
    $total_cost = isset($_POST['total_cost']) && !empty($_POST['total_cost']) ? floatval(number_format((float) sanitize_text_field($_POST['total_cost']), 2, '.', '')) : 0.00;
    $page_url = isset($_POST['page_url']) ? esc_url($_POST['page_url']) : '';
    $venue_name = sanitize_text_field($_POST['venue_name']);
    $venue_name = wp_unslash($venue_name);
    $unique_id = isset($_POST['unique_id']) ? sanitize_text_field($_POST['unique_id']) : '';

    $bookingAlreadyExisted = false;

    $currentDateTime = new \DateTime($current_time); // Create a DateTime object for the current time
    $startDateTime = new \DateTime($start_time); // Create a DateTime object for the start time

    $sendEmail = true;

    if (empty($name) || empty($start_time) || empty($end_time)) {
        $success = false;
        $errorMessage = 'Name, start time, and end time are required.';
    }

    // Check if the start time is in the past
    if (!$isBookingStaff && $startDateTime < $currentDateTime) {
        $success = false;
        $errorMessage = 'The start time for this booking is in the past. You may only add or make changes to a booking with a future start time.';
    }

    // Function to skip weekends
    function skipWeekends(\DateTime $date, int $days): \DateTime {
        while ($days > 0) {
            $date->modify('-1 day'); // Move back one day
            if (!in_array($date->format('N'), [6, 7])) { // Skip Saturdays (6) and Sundays (7)
                $days--;
            }
        }
        return $date;
    }

    // Check if booking is being made with enough advance notice
    if (!$isBookingStaff) {
        if(!$use_business_days_only) {
            $cutoffDateTime = clone $startDateTime;
            $cutoffDateTime->modify("-$days_before_booking days");
        }
        else {
            $cutoffDateTime = skipWeekends(clone $startDateTime, $days_before_booking);
        }

        // Reset cutoff time to the start of the day for a fair comparison
        $cutoffDateTime->setTime(0, 0, 0);

        if ($currentDateTime->format('Y-m-d') > $cutoffDateTime->format('Y-m-d')) {
            $success = false;
            if($use_business_days_only) {
                $errorMessage = "Bookings must be made at least $days_before_booking business day(s) in advance.";
            }
            else {
                $errorMessage = "Bookings must be made at least $days_before_booking day(s) in advance.";
            }
        }
    }

    // Recheck closures before changing any existing booking or inserting a new one.
    // The submitted end_time is the last selected slot's start; use its adjusted end.
    if ($success) {
        $overlapping_closure = $wpdb->get_var($wpdb->prepare("
            SELECT COUNT(*) FROM {$wpdb->prefix}leanwi_booking_venue_closings
            WHERE (venue_id = %d OR venue_id = -1)
            AND TIMESTAMP(start_date, start_time) < %s
            AND TIMESTAMP(end_date, end_time) > %s
        ", $venue_id, $adjusted_end_time, $startDateTime->format('Y-m-d H:i:s')));
        if ($overlapping_closure > 0) {
            $success = false;
            $errorMessage = 'The venue is closed during the selected booking time. Please choose another date or time.';
        }
    }

    if ($success) {
        $participant_table = $wpdb->prefix . 'leanwi_booking_participant';

        // Check if the unique_id already exists
        if (!empty($unique_id)) {
            // Query the existing entry for the unique_id
            $existing_entry = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT end_time FROM $participant_table WHERE unique_id = %s",
                    $unique_id
                )
            );

            // Check if the existing entry has an end_time in the past and
            $endDateTime = new \DateTime($existing_entry->end_time);
            if (!$isBookingStaff && $endDateTime < $currentDateTime) {
                // The booking has already ended; keep the existing entry and generate a new unique_id
                $unique_id = substr(md5(rand()), 0, 7); // Generate a new unique ID
            }
            else {
                if ($isBookingStaff && $endDateTime < $currentDateTime) {
                    // The booking has already ended and booking staff are making changes - don't send an email in this case
                    $sendEmail = false;
                }
                // The booking is still active or a staff member is updating it; delete the existing entry
                $bookingAlreadyExisted = true;
                $delete_result = $wpdb->delete(
                    $participant_table,
                    ['unique_id' => $unique_id],
                    ['%s']
                );

                if ($delete_result === false) {
                    $success = false;
                    $errorMessage = 'Failed to remove the previous booking for unique ID: ' . $unique_id;
                }
            }
        }
        else{
            // Generate a unique_id for the booking
            $unique_id = substr(md5(rand()), 0, 7); // Generates a random 7-character string
        }
    }

    // Insert booking records into leanwi_booking_participant
    if ($success) {
        $insert_result = $wpdb->insert(
            $participant_table,
            [
                'unique_id'            => $unique_id,
                'venue_id'             => $venue_id,
                'recurrence_id'        => $recurrence_id, 
                'name'                 => $name,
                'organization'         => $organization,
                'email'                => $email,
                'phone'                => $phone,
                'physical_address'     => $physical_address,
                'start_time'           => $start_time,
                'end_time'             => $adjusted_end_time,
                'number_of_participants' => $participants,
                'booking_notes'         => $notes,
                'category_id'          => $category,
                'audience_id'          => $audience,
                'total_cost'            => $total_cost
            ],
            ['%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%d', '%f']
        );

        if ($insert_result === false) {
            $success = false;
            $errorMessage = 'Failed to make booking:  DB Error: ' . $wpdb->last_error;
        }
    }

    // If we were passed an email but it's not valid return an error
    if ($success && !empty($email) && !is_email($email)) {
        $success = false;
        $errorMessage = 'Invalid email address. Failed to send confirmation email to user.';
    }

    // Send email if booking is successful
    if ($sendEmail && $success) {
        //Get the email text for the venue
        $email_data_table = $wpdb->prefix . 'leanwi_booking_venue';
        $email_data = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT email_greeting, email_opening_text, email_update_opening_text, email_need_assistance_text, email_modify_booking_text, email_sign_off_text 
                FROM $email_data_table WHERE venue_id = %d",
                $venue_id
            )
        );
        // Ensure $page_url has no query parameters
        $parsed_url = parse_url($page_url);
        $page_url = $parsed_url['scheme'] . '://' . $parsed_url['host'];
        if (isset($parsed_url['path'])) {
            $page_url .= $parsed_url['path'];
        }
        $page_url = rtrim($page_url, '/'); // Remove any trailing '/'

        // Email details
        $to = sanitize_email($email);
        $subject = 'Your Booking Confirmation';
        if ($bookingAlreadyExisted) {
            $subject = 'Your Booking has been updated';
        }
        $message = "<p>" . $email_data->email_greeting . " <strong>" . esc_html($name) . "</strong>,</p>";
        if ($bookingAlreadyExisted) {
            $message .= "<p>" . nl2br(esc_html($email_data->email_update_opening_text)) . "</p>";
        }
        else{
            $message .= "<p>" . nl2br(esc_html($email_data->email_opening_text)) . "</p>";
        }
        $message .= "<p>" . nl2br(esc_html($email_data->email_need_assistance_text)) . "</p>";

        $message .= "<p><strong>Here are the details of your booking:</strong></p>" .
                "<p><strong>Venue:</strong> " . esc_html($venue_name) . "<br>" .
                "<strong>Date:</strong> " . date('F j, Y', strtotime($start_time)) . "<br>" .
                "<strong>Start Time:</strong> " . date('g:i A', strtotime($start_time)) . "<br>" .
                "<strong>End Time:</strong> " . date('g:i A', strtotime($adjusted_end_time)) . "<br>" .
                "<strong>Number of Participants:</strong> $participants<br>" .
                "<strong>Booking Notes:</strong> " . (!empty($notes) ? nl2br(esc_html($notes)) : 'None') . "<br>" . 
                "<strong>Booking ID:</strong> " . $unique_id . "</p>";

        // Conditionally display total cost if greater than 0.00
        if ($total_cost > 0.00) {
            $message .= "<p><strong>Total Cost:</strong> $" . number_format($total_cost, 2) . "</p>";
        }

        $message .= "<p>" . nl2br(esc_html($email_data->email_modify_booking_text));

        //If the user can't update the booking don't display a link back to the booking page
        if($updated_by_staff_only == 1) {
            $message .= "</p>";
        }
        else {
            $message .= " <a href='" . esc_url($page_url) . "?booking_id=" . esc_html($unique_id) . "'>" . esc_url($page_url) . "</a></p>";
        }

        $message .= "<p>" . nl2br(esc_html($email_data->email_sign_off_text)) . "</p>";

        // Set headers to send HTML email
        $headers = "MIME-Version: 1.0" . "\r\n";
        $headers .= "Content-type:text/html;charset=UTF-8" . "\r\n";

        if(is_email($email)) {
            // Send email using wp_mail
            $mail_sent = wp_mail($to, $subject, $message, $headers);

            // Handle email sending result (if necessary)
            if (!$mail_sent) {
                $errorMessage = "Booking successful, but failed to send confirmation email to user. Please take note of your booking number now: ";
            }
        }
        
        //Add extra details to bottom of message for admins
        $message .= "<p> </p>" .
                    "<p><strong>The booker identified themselves as:</strong><br>" .
                    "<strong>Name:</strong> " . (!empty($name) ? esc_html($name) : 'None') . "<br>" .
                    "<strong>Organization:</strong> " . (!empty($organization) ? esc_html($organization) : 'None') . "<br>" .
                    "<strong>Phone:</strong> " . (!empty($phone) ? esc_html($phone) : 'None') . "<br>" .
                    "<strong>Email:</strong> " . (!empty($email) ? esc_html($email) : 'None') . "<br>" .
                    "<strong>Physical Address:</strong> " . (!empty($physical_address) ? esc_html($physical_address) : 'None') . "</p>";

        if ($send_admin_email === 'yes' && !empty($admin_email_address)){
            if (!is_email($admin_email_address)) {
                $success = false;
                $errorMessage .= 'Invalid admin email address. Failed to send confirmation email to administrator.';
            }
            
            $to = $admin_email_address;
            $subject = 'A booking has been made!';
            if ($bookingAlreadyExisted) {
                $subject = 'A booking has been updated';
            }

            $admin_message = "<p>Hello administrator, the following booking has been made.<br></p> $message";
            $admin_mail_sent = wp_mail($to, $subject, $admin_message, $headers);
            if (!$admin_mail_sent) {
                $errorMessage .= 'Booking successful, but failed to send confirmation email to administrator.';
            }
        }

        if (!empty($venue_admin_email)){
            if (!is_email($venue_admin_email)) {
                $success = false;
                $errorMessage .= 'Invalid venue admin email address. Failed to send confirmation email to venue administrator.';
            }
            
            $to = $venue_admin_email;
            $subject = 'A booking has been made!';
            if ($bookingAlreadyExisted) {
                $subject = 'A booking has been updated';
            }
            $admin_message = "<p>Hello venue administrator, the following booking has been made.<br></p> $message";
            $admin_mail_sent = wp_mail($to, $subject, $admin_message, $headers);
            if (!$admin_mail_sent) {
                $errorMessage .= 'Booking successful, but failed to send confirmation email to venue administrator.';
            }
        }
    }

    // Send JSON response back to the client
    $response = [
        'message' => $success ? "Booking successful! If an email address was not provided please take note of your booking number now: " : esc_html($errorMessage),
        'unique_id' => $unique_id
    ];

    if($success) {
        wp_send_json_success($response);
    }
    else {
        wp_send_json_error($response);
    }
}
?>