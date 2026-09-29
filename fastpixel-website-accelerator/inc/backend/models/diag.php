<?php
/**
 * Base model for FastPixel diagnostics tests.
 *
 * Concrete diagnostics tests (see inc/backend/models/diag-tests/*.php)
 * extend this abstract class, implement test() and l10n_name(), then
 * self-register with the FASTPIXEL_Diag controller via the constructor.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Diag_Test')) {
    /**
     * Abstract base class for all diagnostics tests.
     *
     * Handles shared state (name, order, pass/fail flag, notification
     * messages) and auto-registration with the FASTPIXEL_Diag controller.
     */
    abstract class FASTPIXEL_Diag_Test
    {
        /**
         * Sort order used when the diag controller renders the tests list.
         *
         * @var int
         */
        protected $order_id = 0;

        /**
         * Localized test name (populated by l10n_name() on init).
         *
         * @var string
         */
        protected $name;

        /**
         * Whether the test currently passes.
         *
         * @var bool
         */
        protected $passed = false;

        /**
         * Notification messages produced by this test.
         *
         * Each entry: ['text' => string, 'type' => string, 'dismissible' => bool, 'id' => ?string]
         *
         * @var array<int, array<string, mixed>>
         */
        protected $notification_messages = [];

        /**
         * True when get_display() returns a structured array (rendered as a table).
         *
         * @var bool
         */
        protected $array_result = false;

        /**
         * True to render this test on the "Diagnostics" tab.
         *
         * @var bool
         */
        protected $visible_on_diagnostics_page = true;

        /**
         * Constructor: registers the test with the diagnostics controller
         * and schedules l10n_name() on the `init` hook.
         */
        public function __construct()
        {
            if (!class_exists('FASTPIXEL\FASTPIXEL_Diag')) {
                return;
            }
            $diag_controller = FASTPIXEL_Diag::get_instance();
            $diag_controller->add_test_model($this);
            add_action('init', [$this, 'l10n_name'], 10);
        }

        /**
         * @return int Sort order id for this test.
         */
        public function get_order_id() {
            return $this->order_id;
        }

        /**
         * Appends a notification message to this test's message list.
         *
         * @param string      $text        Message text (may contain HTML).
         * @param string      $type        Severity: 'error', 'warning', 'success', 'notice'.
         * @param bool        $dismissible Whether the notice can be dismissed.
         * @param string|null $id          Optional sanitized identifier for dismiss tracking.
         * @return void
         */
        protected function add_notification_message($text, $type = 'error', $dismissible = false, $id = null)
        {
            $message = [
                'text'        => $text,
                'type'        => $type,
                'dismissible' => (bool) $dismissible
            ];
            if (!empty($id)) {
                $message['id'] = sanitize_key($id);
            }
            $this->notification_messages[] = $message;
        }

        /**
         * Runs the diagnostic. Subclasses populate $passed / notifications.
         *
         * @return void
         */
        abstract public function test();

        /**
         * Result of the activation-time variant of this test.
         *
         * Subclasses may override to gate plugin activation. Default: allow.
         *
         * @return bool True if activation may proceed.
         */
        public function activation_test() {
            return true;
        }

        /**
         * Runs the test and returns a summary payload for UI rendering.
         *
         * @return array{name:string, status:bool, notification_messages:array, array_result:bool, display:mixed}
         */
        public function get_information() {
            //running test before return tests info
            $this->test();
            return [
                'name'                  => $this->name,
                'status'                => $this->passed,
                'notification_messages' => $this->notification_messages,
                'array_result'          => $this->array_result,
                'display'               => $this->get_display()
            ];
        }

        /**
         * Value rendered in the "status" column on the diagnostics tab.
         *
         * Subclasses may override to return HTML or a structured array
         * (in which case $array_result should be true).
         *
         * @return mixed True/false for a simple pass/fail badge, string HTML, or array.
         */
        public function get_display() {
            return $this->passed;
        }

        /**
         * @return bool Whether this test should render on the diagnostics tab.
         */
        public function display_on_diag_page() {
            return $this->visible_on_diagnostics_page;
        }

        /**
         * Populates $name with the localized test title. Called on `init`.
         *
         * @return void
         */
        abstract public function l10n_name();
    }
}
