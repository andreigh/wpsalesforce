<?php
/**
 * Plugin Name: Salesforce Contact Sync
 * Plugin URI: 
 * Description: Creates WordPress users from Salesforce
 * Version: 1.0.24
 * Author: Andrei Gheorghe
 * Author URI: 
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: salesforce-contact-sync
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

class Salesforce_Contact_Sync {
    private $log_file;
    private $log_max_size = 1048576; // 1MB in bytes

    public function __construct() {
        $this->log_file = WP_CONTENT_DIR . '/salesforce-contact-sync.log';
        
        // Check if log directory is writable
        if (!is_writable(dirname($this->log_file))) {
            add_action('admin_notices', array($this, 'log_directory_error'));
        }
        
        add_action('rest_api_init', array($this, 'register_endpoint'));
        add_action('admin_menu', array($this, 'add_admin_menu'));
    }

    public function log_directory_error() {
        ?>
        <div class="notice notice-error">
            <p>The log directory for Salesforce Contact Sync is not writable. Please check permissions for: <?php echo esc_html(dirname($this->log_file)); ?></p>
        </div>
        <?php
    }

    public function add_admin_menu() {
        add_menu_page(
            'Salesforce Contact Sync',
            'Salesforce Sync',
            'manage_options',
            'salesforce-contact-sync',
            array($this, 'render_settings_page'),
            'dashicons-groups'
        );
    }

    public function render_settings_page() {
        if (!current_user_can('manage_options')) {
            return;
        }

        // Handle log file download
        if (isset($_GET['download_log']) && check_admin_referer('download_log')) {
            $this->download_log_file();
            exit;
        }

        // Handle log file clear
        if (isset($_POST['clear_log']) && check_admin_referer('clear_log')) {
            $this->clear_log_file();
            echo '<div class="notice notice-success"><p>Log file cleared successfully.</p></div>';
        }

        ?>
        <div class="wrap">
            <h1>Salesforce Contact Sync Settings</h1>
            
            <div class="card">
                <h2>Endpoint Information</h2>
                <p>Your Salesforce Outbound Message endpoint URL:</p>
                <code><?php echo esc_url(rest_url('salesforce/v1/contact')); ?></code>
                <p>SOAP Action: notifications</p>
            </div>

            <div class="card">
                <h2>Error Log</h2>
                <div class="log-actions">
                    <form method="post" style="display: inline;">
                        <?php wp_nonce_field('clear_log'); ?>
                        <input type="submit" name="clear_log" class="button" value="Clear Log">
                    </form>
                    <a href="<?php echo esc_url(wp_nonce_url(add_query_arg('download_log', '1'), 'download_log')); ?>" class="button">Download Log</a>
                </div>
                <div class="log-content">
                    <pre><?php echo esc_html($this->get_log_content()); ?></pre>
                </div>
            </div>
        </div>

        <style>
            .log-content {
                background: #f1f1f1;
                padding: 10px;
                margin-top: 10px;
                max-height: 500px;
                overflow-y: auto;
            }
            .log-actions {
                margin-bottom: 10px;
            }
            .card {
                background: #fff;
                padding: 20px;
                margin-top: 20px;
                box-shadow: 0 1px 3px rgba(0,0,0,0.1);
            }
        </style>
        <?php
    }

    private function log_message($message, $type = 'info') {
        try {
            $timestamp = current_time('mysql');
            $log_entry = sprintf("[%s] [%s] %s\n", $timestamp, strtoupper($type), $message);
            
            // Check if log file exists and rotate if too large
            if (file_exists($this->log_file) && filesize($this->log_file) > $this->log_max_size) {
                $this->rotate_log_file();
            }
            
            if (!error_log($log_entry, 3, $this->log_file)) {
                throw new Exception('Failed to write to log file');
            }
        } catch (Exception $e) {
            // Silently fail logging to prevent breaking the main functionality
            error_log('Salesforce Contact Sync logging error: ' . $e->getMessage());
        }
    }

    private function rotate_log_file() {
        $backup_file = $this->log_file . '.1';
        if (file_exists($backup_file)) {
            unlink($backup_file);
        }
        rename($this->log_file, $backup_file);
    }

    private function get_log_content() {
        if (!file_exists($this->log_file)) {
            return 'No log entries yet.';
        }
        return file_get_contents($this->log_file);
    }

    private function clear_log_file() {
        if (file_exists($this->log_file)) {
            file_put_contents($this->log_file, '');
        }
    }

    private function download_log_file() {
        if (!file_exists($this->log_file)) {
            wp_die('Log file does not exist.');
        }

        // Clear any previous output
        if (ob_get_level()) {
            ob_end_clean();
        }

        // Set headers for file download
        header('Content-Type: text/plain');
        header('Content-Disposition: attachment; filename="salesforce-contact-sync.log"');
        header('Content-Length: ' . filesize($this->log_file));
        header('Cache-Control: no-cache, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');

        // Read and output the file
        readfile($this->log_file);
        exit;
    }

    public function register_endpoint() {
        // Register SOAP endpoint
        register_rest_route('salesforce/v1', '/contact', array(
            'methods' => 'POST',
            'callback' => array($this, 'handle_contact_creation'),
            'permission_callback' => function($request) {
                // Log request headers
                $headers = $request->get_headers();
                $this->log_message('Request headers: ' . json_encode($headers), 'debug');
                
                // Log SOAP Action
                $soap_action = isset($_SERVER['HTTP_SOAPACTION']) ? $_SERVER['HTTP_SOAPACTION'] : 'not set';
                $this->log_message('SOAP Action: ' . $soap_action, 'debug');
                
                // Log request method
                $this->log_message('Request method: ' . $_SERVER['REQUEST_METHOD'], 'debug');
                
                // Log remote IP
                $this->log_message('Remote IP: ' . $_SERVER['REMOTE_ADDR'], 'debug');
                
                // For Salesforce Outbound Messages, we'll accept requests with empty SOAP Action
                // as they sometimes send it as "" (empty quotes)
                $is_valid = true;
                $this->log_message('Permission check result: ' . ($is_valid ? 'allowed' : 'denied'), 'debug');
                
                return $is_valid;
            }
        ));

        // Register JSON endpoint
        register_rest_route('salesforce/v1', '/contact/json', array(
            'methods' => 'POST',
            'callback' => array($this, 'handle_json_contact_creation'),
            'permission_callback' => function($request) {
                // Log request headers
                $headers = $request->get_headers();
                $this->log_message('JSON Request headers: ' . json_encode($headers), 'debug');
                
                // Log request method
                $this->log_message('JSON Request method: ' . $_SERVER['REQUEST_METHOD'], 'debug');
                
                // Log remote IP
                $this->log_message('JSON Remote IP: ' . $_SERVER['REMOTE_ADDR'], 'debug');
                
                return true;
            }
        ));

        // Register manual subscription creation endpoint (GET)
        register_rest_route('salesforce/v1', '/subscription', array(
            'methods' => 'GET',
            'callback' => array($this, 'handle_manual_subscription'),
            'permission_callback' => function($request) {
                return current_user_can('manage_options');
            }
        ));

        // Register manual user notification endpoint (GET)
        register_rest_route('salesforce/v1', '/notify', array(
            'methods' => 'GET',
            'callback' => array($this, 'handle_manual_notify'),
            'permission_callback' => function($request) {
                return current_user_can('manage_options');
            }
        ));
    }

    public function handle_json_contact_creation($request) {
        // Get JSON data
        $json_data = $request->get_json_params();
        $this->log_message('Received JSON data: ' . json_encode($json_data), 'debug');

        // Validate required fields
        if (empty($json_data['Email'])) {
            $error_message = 'Email is required';
            $this->log_message($error_message, 'error');
            return new WP_REST_Response(array('error' => $error_message), 400);
        }

        // Prepare contact data
        $contact_data = array(
            'Id' => uniqid('json_'), // Generate a unique ID for JSON requests
            'Email' => sanitize_email($json_data['Email']),
            'FirstName' => sanitize_text_field($json_data['FirstName'] ?? ''),
            'LastName' => sanitize_text_field($json_data['LastName'] ?? '')
        );

        // Process the contact creation
        $result = $this->process_contact_creation($contact_data);
        
        if (is_wp_error($result)) {
            return new WP_REST_Response(array('error' => $result->get_error_message()), 400);
        }

        return new WP_REST_Response(array(
            'success' => true,
            'message' => 'User created successfully',
            'user_id' => $result
        ), 200);
    }

    private function process_contact_creation($contact_data) {
        // Check if user already exists with this email
        if (email_exists($contact_data['Email'])) {
            $error_message = 'User with email ' . $contact_data['Email'] . ' already exists';
            $this->log_message($error_message, 'warning');
            return new WP_Error('user_exists', $error_message);
        }

        // Generate a random password
        $password = wp_generate_password(12, true);

        // Verify subscriber role exists
        if (!get_role('subscriber')) {
            $error_message = 'Subscriber role does not exist';
            $this->log_message($error_message, 'error');
            return new WP_Error('role_missing', $error_message);
        }

        // Create user data array
        $user_data = array(
            'user_login'    => $contact_data['Email'],
            'user_email'    => $contact_data['Email'],
            'user_pass'     => $password,
            'first_name'    => $contact_data['FirstName'] ?? '',
            'last_name'     => $contact_data['LastName'] ?? '',
            'role'          => 'subscriber'
        );

        // Create the user
        $user_id = wp_insert_user($user_data);

        if (is_wp_error($user_id)) {
            $error_message = 'Failed to create user: ' . $user_id->get_error_message();
            $this->log_message($error_message, 'error');
            return $user_id;
        }

        $this->log_message('User created successfully with ID: ' . $user_id, 'debug');

        // Attempt to add Paid Member Subscriptions membership
        $subscription_result = $this->create_pms_subscription_for_user($user_id);
        if (is_array($subscription_result)) {
            $this->log_message('Subscription creation result: ' . json_encode($subscription_result), $subscription_result['success'] ? 'success' : 'warning');
        }

        // Send welcome email
        wp_new_user_notification($user_id, null, 'user');

        return $user_id;
    }

    /**
     * Creates a Paid Member Subscriptions membership for the given user ID.
     * Returns an array with keys: success (bool), message (string), subscription_id (int|null)
     */
    private function create_pms_subscription_for_user($user_id) {
        $result = array(
            'success' => false,
            'message' => '',
            'subscription_id' => null
        );

        if (!class_exists('PMS_Member_Subscription')) {
            $this->log_message('Paid Member Subscriptions plugin is not active', 'warning');
            $result['message'] = 'Paid Member Subscriptions plugin is not active';
            return $result;
        }

        try {
            $subscription_plan_id = 16998; // Your subscription plan ID
            $this->log_message('Attempting to create subscription for user ID: ' . $user_id . ' with plan ID: ' . $subscription_plan_id, 'debug');
            $subscription = new PMS_Member_Subscription();
            $subscription->user_id = $user_id;
            $subscription->subscription_plan_id = $subscription_plan_id;
            $subscription->start_date = current_time('mysql');
            $this->log_message('Subscription data prepared: ' . json_encode(array(
                'user_id' => $subscription->user_id,
                'plan_id' => $subscription->subscription_plan_id,
                'start_date' => $subscription->start_date,
                'status' => 'active'
            )), 'debug');

            if (method_exists($subscription, 'insert')) {
                $this->log_message('Calling insert() on PMS_Member_Subscription', 'debug');
                $subscription_id = $subscription->insert(array(
                    'user_id' => $subscription->user_id,
                    'subscription_plan_id' => $subscription->subscription_plan_id,
                    'start_date' => $subscription->start_date,
                    'status' => 'active'
                ));
                if ($subscription_id) {
                    $this->log_message('Successfully added subscription with ID: ' . $subscription_id, 'success');
                    $result['success'] = true;
                    $result['subscription_id'] = (int) $subscription_id;
                    $result['message'] = 'Subscription created';
                } else {
                    $this->log_message('Failed to add subscription - insert() returned false', 'error');
                    $result['message'] = 'Failed to add subscription via insert()';
                }
            } elseif (method_exists($subscription, 'save')) {
                $this->log_message('insert() not available, attempting save() on PMS_Member_Subscription', 'warning');
                if (method_exists($subscription, 'set_instance')) {
                    $this->log_message('Setting status via set_instance() before save()', 'debug');
                    $subscription->set_instance(array('status' => 'active'));
                }
                $save_result = $subscription->save();
                if ($save_result) {
                    $this->log_message('Subscription save() returned truthy result', 'success');
                    $result['success'] = true;
                    $result['message'] = 'Subscription saved';
                } else {
                    $this->log_message('Failed to add subscription - save() returned false', 'error');
                    $result['message'] = 'Failed to add subscription via save()';
                }
            } else {
                $this->log_message('Neither insert() nor save() exists on PMS_Member_Subscription. Possible version mismatch.', 'error');
                $result['message'] = 'No insert/save available on PMS_Member_Subscription';
            }
        } catch (Throwable $e) {
            $this->log_message('Error adding subscription (' . get_class($e) . '): ' . $e->getMessage(), 'error');
            $result['message'] = 'Exception: ' . $e->getMessage();
        }

        return $result;
    }

    // GET /wp-json/salesforce/v1/subscription?email=someone@example.com
    public function handle_manual_subscription($request) {
        $email = sanitize_email($request->get_param('email'));
        if (empty($email) || !is_email($email)) {
            $error_message = 'A valid email parameter is required';
            $this->log_message($error_message, 'error');
            return new WP_REST_Response(array('error' => $error_message), 400);
        }

        $user = get_user_by('email', $email);
        if (!$user) {
            $error_message = 'User not found for email ' . $email;
            $this->log_message($error_message, 'warning');
            return new WP_REST_Response(array('error' => $error_message), 404);
        }

        $result = $this->create_pms_subscription_for_user($user->ID);
        if (is_array($result) && $result['success']) {
            return new WP_REST_Response(array(
                'success' => true,
                'user_id' => (int) $user->ID,
                'subscription_id' => $result['subscription_id'],
                'message' => $result['message']
            ), 200);
        }

        $message = is_array($result) ? $result['message'] : 'Unknown error creating subscription';
        return new WP_REST_Response(array(
            'error' => $message,
            'user_id' => (int) $user->ID
        ), 400);
    }

    // GET /wp-json/salesforce/v1/notify?email=someone@example.com
    public function handle_manual_notify($request) {
        $email = sanitize_email($request->get_param('email'));
        if (empty($email) || !is_email($email)) {
            $error_message = 'A valid email parameter is required';
            $this->log_message($error_message, 'error');
            return new WP_REST_Response(array('error' => $error_message), 400);
        }

        $user = get_user_by('email', $email);
        if (!$user) {
            $error_message = 'User not found for email ' . $email;
            $this->log_message($error_message, 'warning');
            return new WP_REST_Response(array('error' => $error_message), 404);
        }

        try {
            wp_new_user_notification($user->ID, null, 'user');
            $this->log_message('Triggered wp_new_user_notification for user ID: ' . (int) $user->ID, 'info');
            return new WP_REST_Response(array(
                'success' => true,
                'user_id' => (int) $user->ID,
                'message' => 'Notification triggered'
            ), 200);
        } catch (Throwable $e) {
            $this->log_message('Error triggering notification (' . get_class($e) . '): ' . $e->getMessage(), 'error');
            return new WP_REST_Response(array(
                'error' => 'Exception: ' . $e->getMessage(),
                'user_id' => (int) $user->ID
            ), 500);
        }
    }

    public function handle_contact_creation($request) {
        // Get raw SOAP request
        $raw_body = $request->get_body();
        $this->log_message('Raw SOAP request length: ' . strlen($raw_body) . ' bytes', 'debug');
        $this->log_message('Raw SOAP request: ' . $raw_body, 'debug');

        // Parse SOAP request
        $parsed_data = $this->parse_soap_request($raw_body);
        if (empty($parsed_data)) {
            $error_message = 'Failed to parse SOAP request';
            $this->log_message($error_message, 'error');
            return $this->create_soap_response(false, $error_message);
        }

        // Handle session establishment
        if ($parsed_data['type'] === 'session') {
            $this->log_message('Session established with Salesforce', 'info');
            return $this->create_soap_response(true, 'Session established');
        }

        // Handle contact notification
        $soap_data = $parsed_data['data'];
        $this->log_message('SOAP data parsed successfully', 'debug');

        // Extract contact data from SOAP
        $contact_data = $this->extract_contact_data($soap_data);
        if (empty($contact_data)) {
            $error_message = 'Failed to extract contact data';
            $this->log_message($error_message, 'error');
            return $this->create_soap_response(false, $error_message);
        }

        $this->log_message('Extracted contact data: ' . json_encode($contact_data), 'debug');

        // Process the contact creation
        $result = $this->process_contact_creation($contact_data);
        
        if (is_wp_error($result)) {
            return $this->create_soap_response(false, $result->get_error_message());
        }

        return $this->create_soap_response(true, 'User created successfully with ID: ' . $result);
    }

    private function parse_soap_request($raw_body) {
        // Simple XML parsing for SOAP request
        try {
            // Validate XML structure
            if (empty($raw_body)) {
                throw new Exception('Empty request body');
            }

            $xml = simplexml_load_string($raw_body);
            if ($xml === false) {
                throw new Exception('Invalid XML structure');
            }
            
            // Register namespaces
            $xml->registerXPathNamespace('soapenv', 'http://schemas.xmlsoap.org/soap/envelope/');
            $xml->registerXPathNamespace('out', 'http://soap.sforce.com/2005/09/outbound');
            $xml->registerXPathNamespace('sf', 'urn:sobject.enterprise.soap.sforce.com');
            
            // Validate SOAP envelope
            $envelope = $xml->xpath('//soapenv:Envelope');
            if (empty($envelope)) {
                throw new Exception('Invalid SOAP envelope');
            }

            // Check for session establishment
            $session_notification = $xml->xpath('//out:notifications[not(out:Notification)]');
            if (!empty($session_notification)) {
                $this->log_message('Received session establishment from Salesforce', 'info');
                // Return success response for session establishment
                return array(
                    'type' => 'session',
                    'data' => array(
                        'OrganizationId' => (string)$session_notification[0]->OrganizationId,
                        'ActionId' => (string)$session_notification[0]->ActionId
                    )
                );
            }

            // Get the contact notification
            $notification = $xml->xpath('//out:Notification');
            if (empty($notification)) {
                throw new Exception('No notification found in SOAP message');
            }
            
            // Log the notification data for debugging
            $this->log_message('Notification data: ' . $notification[0]->asXML(), 'debug');
            
            return array(
                'type' => 'contact',
                'data' => $notification[0]
            );
        } catch (Exception $e) {
            $this->log_message('SOAP parse error: ' . $e->getMessage(), 'error');
            return null;
        }
    }

    private function extract_contact_data($soap_data) {
        $contact_data = array();
        
        try {
            // Register the Salesforce namespace
            $soap_data->registerXPathNamespace('sf', 'urn:sobject.enterprise.soap.sforce.com');
            
            // Extract and sanitize fields from SOAP data using XPath
            $contact_data['Id'] = sanitize_text_field((string)$soap_data->xpath('.//sf:Id')[0]);
            $contact_data['FirstName'] = sanitize_text_field((string)$soap_data->xpath('.//sf:FirstName')[0]);
            $contact_data['LastName'] = sanitize_text_field((string)$soap_data->xpath('.//sf:LastName')[0]);
            $contact_data['Email'] = sanitize_email((string)$soap_data->xpath('.//sf:Email')[0]);
            
            // Log the extracted data for debugging
            $this->log_message('Raw extracted data: ' . json_encode(array(
                'Id' => (string)$soap_data->xpath('.//sf:Id')[0],
                'FirstName' => (string)$soap_data->xpath('.//sf:FirstName')[0],
                'LastName' => (string)$soap_data->xpath('.//sf:LastName')[0],
                'Email' => (string)$soap_data->xpath('.//sf:Email')[0]
            )), 'debug');
            
            // Validate email format
            if (!is_email($contact_data['Email'])) {
                throw new Exception('Invalid email format: ' . $contact_data['Email']);
            }
            
            return $contact_data;
        } catch (Exception $e) {
            $this->log_message('Data extraction error: ' . $e->getMessage(), 'error');
            return null;
        }
    }

    private function create_soap_response($success, $message) {
        $response = '<?xml version="1.0" encoding="UTF-8"?>
<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:out="http://soap.sforce.com/2005/09/outbound">
   <soapenv:Body>
      <out:notificationsResponse>
         <out:Ack>' . ($success ? 'true' : 'false') . '</out:Ack>
         <out:Message>' . esc_html($message) . '</out:Message>
      </out:notificationsResponse>
   </soapenv:Body>
</soapenv:Envelope>';

        return new WP_REST_Response($response, 200, array('Content-Type' => 'text/xml'));
    }
}

// Initialize the plugin
new Salesforce_Contact_Sync(); 

add_filter( 'wp_new_user_notification_email', 'custom_new_user_notification_email', 10, 3 );
function custom_new_user_notification_email( $wp_new_user_notification_email, $user, $blogname ) {
    $user_login = stripslashes( $user->user_login );
    $user_email = stripslashes( $user->user_email );
    $set_password_url = wp_lostpassword_url();

    $message  = "Hi " . $user->first_name . ",\n\n";
    $message .= "Welcome to the CCR's Seeds of Wisdom Circle (https://www.centerforcontemplativeresearch.org/seeds-of-wisdom/)!\n\n";
    $message .= "Your account has been created. Please visit the Seeds of Wisdom Library access page to log in.\n\n";
    $message .= "Your login details are:\n\n";
    $message .= "Username: " . $user_email . "\n";
    $message .= "Set your password here: " . $set_password_url . "\n\n";
    $message .= "We wish you the best in your learning and practice!\n\n";
    $message .= "Warm regards,\n\nThe CCR Team";

    return array(
        'to'      => $user_email,
        'subject' => 'Welcome to CCR\'s Seeds of Wisdom Circle',
        'headers' => '',
        'message' => $message,
    );
}
