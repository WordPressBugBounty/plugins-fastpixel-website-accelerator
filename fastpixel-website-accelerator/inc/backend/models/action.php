<?php
/**
 * Base model for FastPixel admin-post actions.
 *
 * Concrete action models (see inc/backend/models/actions/*.php) extend this
 * abstract class and implement do_action(). Controllers that dispatch the
 * `fastpixel-action` request read status through get_status() to decide
 * whether to show a flash notice and/or perform a redirect. Some action
 * subclasses call exit after handling AJAX/admin-post requests.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Action_Model')) {
    /**
     * Abstract base class for admin-post request handlers ("actions").
     *
     * Handles the shared boilerplate: POST detection, nonce verification,
     * error/message accumulation and redirect targets. Subclasses only need
     * to implement do_action().
     */
    abstract class FASTPIXEL_Action_Model {

        /**
         * Name of the action, used as the nonce action string.
         *
         * @var string
         */
        public $action_name;

        /**
         * True when the current request is a POST request.
         *
         * @var bool
         */
        public $is_post_request = false;

        /**
         * True when the fastpixel-nonce POST field matches $action_name.
         *
         * @var bool
         */
        public $nonce_verified = false;

        /**
         * True when the action reported an error via add_error().
         *
         * @var bool
         */
        private $error = false;

        /**
         * Human-readable error/notice message, if any.
         *
         * @var string|null
         */
        private $error_message;

        /**
         * Message severity ('warning', 'error', 'success', 'notice').
         *
         * @var string
         */
        private $message_type = 'warning'; //

        /**
         * True when the action requested a redirect through add_redirect().
         *
         * @var bool
         */
        private $do_redirect = false;

        /**
         * Redirect target URL when $do_redirect is true.
         *
         * @var string|null
         */
        private $redirect_to = null;

        /**
         * Constructor: stores the action name and inspects the current request.
         *
         * @param string $action_name Nonce/action identifier for this action.
         */
        public function __construct($action_name) {
            if ($action_name) {
                $this->action_name = $action_name;
            }
            $this->check_is_post_request();
        }

        /**
         * Detects POST requests and verifies the fastpixel-nonce POST field.
         *
         * Populates $is_post_request and $nonce_verified as side effects.
         *
         * @return void
         */
        protected function check_is_post_request()
        {
            if (!isset($_SERVER['REQUEST_METHOD']) ||
                sanitize_text_field($_SERVER['REQUEST_METHOD']) !== 'POST') // no post, nothing to check, return silent.
            {
                $this->is_post_request = false;
                return;
            }
            if (isset($_POST['fastpixel-nonce']) && wp_verify_nonce(sanitize_key($_POST['fastpixel-nonce']), $this->action_name)) {
                $this->nonce_verified = true;
            }
            $this->is_post_request = true;
        }

        /**
         * Executes the action logic. Implemented by subclasses.
         *
         * @return void
         */
        abstract protected function do_action();

        /**
         * Records an error message + type for later reporting via get_status().
         *
         * @param string $message      Error message to display.
         * @param string $message_type One of 'warning', 'error', 'success', 'notice'.
         * @return void
         */
        protected function add_error($message, $message_type = 'warning') {
            $this->error = true;
            $this->error_message = $message;
            if ($message_type) {
                $this->message_type = $message_type;
            }
        }

        /**
         * Marks the action as requesting a redirect after execution.
         *
         * @param string|null $redirect_to Absolute or relative URL to redirect to.
         * @return void
         */
        protected function add_redirect($redirect_to = null) {
            $this->do_redirect = true;
            if ($redirect_to) {
                $this->redirect_to = $redirect_to;
            }
        }

        /**
         * Cancels a previously-requested redirect.
         *
         * @return void
         */
        protected function remove_redirect()
        {
            $this->do_redirect = false;
            $this->redirect_to = null;
        }

        /**
         * Returns the accumulated result for a completed action.
         *
         * @return array{error:bool, message:string|null, message_type:string, do_redirect:bool, redirect_to:string|null}
         */
        public function get_status()
        {
            return [
                'error' => $this->error, 
                'message' => $this->error_message, 
                'message_type' => $this->message_type,
                'do_redirect' => $this->do_redirect,
                'redirect_to' => $this->redirect_to
            ];
        }
    }
}
