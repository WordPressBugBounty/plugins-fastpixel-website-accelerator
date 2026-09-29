<?php
/**
 * FastPixel cache hit/miss statistics tracker.
 *
 * Maintains three JSON counters (totals, per-day, per-hour) inside
 * `<cache-dir>/stats/` and exposes them for admin UIs via {@see get_stats()}
 * and the `wp_ajax_fastpixel_reset_stats` handler.
 *
 * @package FASTPIXEL
 */

namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Stats')) {
    /**
     * Persistent hit/miss statistics store.
     *
     * Singleton (see {@see self::get_instance()}). Not self-instantiated;
     * {@see FASTPIXEL_Cache_Files::serve()} lazy-loads it.
     *
     * Files under `<cache-dir>/stats/`:
     * - `cache_stats.json` - lifetime hit/miss counters (+ last_reset).
     * - `daily_stats.json` - per-day counters, capped to the most recent
     *   30 entries.
     * - `hourly_stats.json` - per-hour counters, capped similarly.
     * - `stats.lock` - file-based mutex acquired via {@see acquire_lock()}.
     *
     * Registers the `wp_ajax_fastpixel_reset_stats` AJAX handler in the
     * constructor.
     */
    class FASTPIXEL_Stats
    {
        /** @var bool Debug flag (compile-time). */
        protected $debug = false;
        /** @var self|null Singleton instance. */
        protected static $instance;
        /** @var string Absolute path to `<cache-dir>/stats`. */
        protected $stats_dir;
        /** @var string Absolute path to the lifetime totals JSON. */
        protected $stats_file;
        /** @var string Absolute path to the per-day counters JSON. */
        protected $daily_stats_file;
        /** @var string Absolute path to the per-hour counters JSON. */
        protected $hourly_stats_file;
        /** @var string Absolute path to the mutex lock file. */
        protected $lock_file;
        /** @var array<string,int> Lifetime counters. */
        protected $stats_data = array();
        /** @var array<string,array<string,int>> Day-key -> counters. */
        protected $daily_stats_data = array();
        /** @var array<string,array<string,int>> Hour-key -> counters. */
        protected $hourly_stats_data = array();
        /** @var int Maximum seconds to wait for or hold the lock. */
        protected $lock_timeout = 5; // seconds
        /** @var bool True once counters have been read from disk. */
        protected $loaded = false;

        /**
         * Sets up stats file paths, creates the stats directory (with an
         * empty `index.php` guard) and registers the reset AJAX handler.
         *
         * @return void
         */
        public function __construct() {
            self::$instance = $this;
            
            // Set up stats directory and files
            $functions = FASTPIXEL_Functions::get_instance();
            $this->stats_dir = $functions->get_cache_dir() . DIRECTORY_SEPARATOR . 'stats';
            $this->stats_file = $this->stats_dir . DIRECTORY_SEPARATOR . 'cache_stats.json';
            $this->daily_stats_file = $this->stats_dir . DIRECTORY_SEPARATOR . 'daily_stats.json';
            $this->hourly_stats_file = $this->stats_dir . DIRECTORY_SEPARATOR . 'hourly_stats.json';
            $this->lock_file = $this->stats_dir . DIRECTORY_SEPARATOR . 'stats.lock';
            
            // Create stats directory if it doesn't exist
            if (!file_exists($this->stats_dir)) {
                @mkdir($this->stats_dir, 0755, true);
                // Create an empty index.php file to prevent directory listing
                if (file_exists($this->stats_dir)) {
                    @file_put_contents($this->stats_dir . '/index.php', '<?php //silence is golden');
                }
            }

            // Register AJAX handlers for admin
            add_action('wp_ajax_fastpixel_reset_stats', [$this, 'ajax_reset_stats']);
        }

        /**
         * Singleton accessor.
         *
         * @return self
         */
        public static function get_instance() {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Stats();
            }
            return self::$instance;
        }

        /**
         * Record a cache hit.
         *
         * @return bool True when the event was persisted, false when the lock could not be acquired.
         */
        public function record_hit() {//error_log('Recording cache hit');
            $this->record_event('hits');
        }

        /**
         * Record a cache miss.
         *
         * @return bool True when the event was persisted, false when the lock could not be acquired.
         */
        public function record_miss() {
            $this->record_event('misses');
        }

        /**
         * Returns aggregated statistics: lifetime hits/misses, computed
         * hit ratio, and the daily/hourly break-downs.
         *
         * @return array{hits:int,misses:int,total:int,hit_ratio:float,daily:array,hourly:array}
         */
        public function get_stats() {
            $this->load_stats();
            
            // Calculate hit ratio
            $hits = isset($this->stats_data['hits']) ? $this->stats_data['hits'] : 0;
            $misses = isset($this->stats_data['misses']) ? $this->stats_data['misses'] : 0;
            $total = $hits + $misses;
            
            $hit_ratio = ($total > 0) ? ($hits / $total) * 100 : 0;
            
            return array(
                'hits' => $hits,
                'misses' => $misses,
                'total' => $total,
                'hit_ratio' => round($hit_ratio, 2),
                'daily' => $this->get_daily_stats(),
                'hourly' => $this->get_hourly_stats(),
            );
        }

        /**
         * Returns the per-day counters map already loaded in memory.
         *
         * @return array<string,array<string,int>>
         */
        protected function get_daily_stats() {
            return $this->daily_stats_data;
        }

        /**
         * Returns the per-hour counters map already loaded in memory.
         *
         * @return array<string,array<string,int>>
         */
        protected function get_hourly_stats() {
            return $this->hourly_stats_data;
        }

        /**
         * Zeroes the lifetime counters and clears both breakdowns, then
         * persists all three files under the stats lock.
         *
         * @return bool False when the lock could not be acquired.
         */
        public function reset_stats() {
            if ($this->acquire_lock()) {
                $this->stats_data = array(
                    'hits' => 0,
                    'misses' => 0,
                    'last_reset' => time(),
                );
                $this->daily_stats_data = array();
                $this->hourly_stats_data = array();
                
                $this->save_stats();
                $this->save_daily_stats();
                $this->save_hourly_stats();
                
                $this->release_lock();
                return true;
            }
            return false;
        }

        /**
         * Record a cache event (hit or miss).
         *
         * Acquires the file lock, loads current counters, increments the
         * requested bucket in the lifetime, daily and hourly stores, trims
         * the daily/hourly stores, then persists everything and releases
         * the lock.
         *
         * @param string $type Either `'hits'` or `'misses'`; other values are ignored.
         * @return bool
         */
        protected function record_event($type) {
            if (!in_array($type, array('hits', 'misses'))) {
                return false;
            }
            
            // Try to acquire lock to update the stats
            if ($this->acquire_lock()) {
                // Load current stats
                $this->load_stats();
                
                // Update global stats
                if (!isset($this->stats_data[$type])) {
                    $this->stats_data[$type] = 0;
                }
                $this->stats_data[$type]++;
                
                // Update daily stats
                $today = gmdate('Y-m-d');
                if (!isset($this->daily_stats_data[$today])) {
                    $this->daily_stats_data[$today] = array(
                        'hits' => 0,
                        'misses' => 0,
                    );
                }
                $this->daily_stats_data[$today][$type]++;
                
                // Limit daily stats to last 30 days
                $this->daily_stats_data = $this->limit_array_days($this->daily_stats_data, 30);
                
                // Update hourly stats
                $hour = gmdate('Y-m-d H:00:00');
                if (!isset($this->hourly_stats_data[$hour])) {
                    $this->hourly_stats_data[$hour] = array(
                        'hits' => 0,
                        'misses' => 0,
                    );
                }
                $this->hourly_stats_data[$hour][$type]++;
                
                // Limit hourly stats to last 48 hours
                $this->hourly_stats_data = $this->limit_array_days($this->hourly_stats_data, 48, 'Y-m-d H:00:00');
                
                // Save updated stats
                $this->save_stats();
                $this->save_daily_stats();
                $this->save_hourly_stats();
                
                // Release the lock
                $this->release_lock();
                
                return true;
            }
            
            return false;
        }

        /**
         * Load statistics from file.
         *
         * Reads the lifetime counter JSON, initialises defaults if the
         * file is missing/unreadable/empty, and delegates to
         * {@see load_daily_stats()} and {@see load_hourly_stats()}. Sets
         * {@see $loaded} so repeated calls short-circuit.
         *
         * @param bool $force True to reload even if already loaded.
         * @return void
         */
        protected function load_stats($force = false) {
            if (!$force && $this->loaded == true) {
                return;
            }

            //loading stats 
            if (file_exists($this->stats_file)) {
                $content = @file_get_contents($this->stats_file);
                if ($content) {
                    $data = json_decode($content, true);
                    if (is_array($data)) {
                        $this->stats_data = $data;
                    }
                }
            }
            
            // Initialize if empty
            if (empty($this->stats_data)) {
                $this->stats_data = array(
                    'hits' => 0,
                    'misses' => 0,
                    'last_reset' => time(),
                );
            }

            //load daily and hourly stats
            $this->load_daily_stats();
            $this->load_hourly_stats();

            $this->loaded = true;
        }

        /**
         * Load per-day counters from disk into memory (defaulting to
         * an empty array on any failure).
         *
         * @return void
         */
        protected function load_daily_stats() {
            if (file_exists($this->daily_stats_file)) {
                $content = @file_get_contents($this->daily_stats_file);
                if ($content) {
                    $data = json_decode($content, true);
                    if (is_array($data)) {
                        $this->daily_stats_data = $data;
                    }
                }
            }
            
            // Initialize if empty
            if (empty($this->daily_stats_data)) {
                $this->daily_stats_data = array();
            }
        }

        /**
         * Load per-hour counters from disk into memory (defaulting to
         * an empty array on any failure).
         *
         * @return void
         */
        protected function load_hourly_stats() {
            if (file_exists($this->hourly_stats_file)) {
                $content = @file_get_contents($this->hourly_stats_file);
                if ($content) {
                    $data = json_decode($content, true);
                    if (is_array($data)) {
                        $this->hourly_stats_data = $data;
                    }
                }
            }
            
            // Initialize if empty
            if (empty($this->hourly_stats_data)) {
                $this->hourly_stats_data = array();
            }
        }

        /**
         * Persist lifetime counters to disk.
         *
         * @return void
         */
        protected function save_stats() {
            $content = json_encode($this->stats_data);
            @file_put_contents($this->stats_file, $content);
        }

        /**
         * Persist per-day counters to disk.
         *
         * @return void
         */
        protected function save_daily_stats() {
            $content = json_encode($this->daily_stats_data);
            @file_put_contents($this->daily_stats_file, $content);
        }

        /**
         * Persist per-hour counters to disk.
         *
         * @return void
         */
        protected function save_hourly_stats() {
            $content = json_encode($this->hourly_stats_data);
            @file_put_contents($this->hourly_stats_file, $content);
        }

        /**
         * Acquire the mutex protecting the stats files.
         *
         * Spins with 50ms sleeps for up to `lock_timeout` seconds; if the
         * existing lock file is older than the timeout it is considered
         * stale and removed. On success creates (touches) the lock file.
         *
         * @return bool True if the lock was acquired, false on timeout.
         */
        protected function acquire_lock() {
            $start_time = microtime(true);
            
            // Atomically create the lock file; 'x' fails when it already exists,
            // so two processes can never both leave this loop holding the lock.
            $handle = false;
            while (($handle = @fopen($this->lock_file, 'x')) === false) {
                // Check if the lock has expired
                $lock_time = @filemtime($this->lock_file);
                if ($lock_time && (time() - $lock_time > $this->lock_timeout)) {
                    @unlink($this->lock_file);
                } else {
                    // Wait a bit before trying again
                    usleep(50000); // 50ms
                }
                
                // Prevent infinite loop
                if ((microtime(true) - $start_time) > $this->lock_timeout) {
                    return false;
                }
            }
            
            fclose($handle);
            return true;
        }

        /**
         * Release the stats mutex by deleting the lock file (if any).
         *
         * @return void
         */
        protected function release_lock() {
            if (file_exists($this->lock_file)) {
                @unlink($this->lock_file);
            }
        }

        /**
         * Limit an array to the most recent entries.
         *
         * Sorts by key (assumed to be a date string in `$format`) and
         * returns only the last `$days` entries.
         *
         * @param array<string,mixed> $data   Map keyed by date string.
         * @param int                 $days   Number of entries to keep.
         * @param string              $format Date format used for keys (unused for the
         *                                    actual truncation, kept for context).
         * @return array<string,mixed>
         */
        protected function limit_array_days($data, $days, $format = 'Y-m-d') {
            if (count($data) <= $days) {
                return $data;
            }
            
            // Sort by date key
            ksort($data);
            
            // Keep only the most recent entries
            return array_slice($data, -$days, null, true);
        }

        /**
         * `wp_ajax_fastpixel_reset_stats` handler.
         *
         * Verifies the `fastpixel_reset_stats` nonce and the
         * `manage_options` capability before delegating to
         * {@see reset_stats()}. Responds with wp_send_json_success/error.
         *
         * @return void
         */
        public function ajax_reset_stats()
        {
            check_ajax_referer('fastpixel_reset_stats', 'nonce');

            if (!current_user_can('manage_options')) {
                wp_send_json_error('Permission denied');
            }

            $result = $this->reset_stats();

            if ($result) {
                wp_send_json_success();
            } else {
                wp_send_json_error('Failed to reset stats');
            }
        }
    }
}
