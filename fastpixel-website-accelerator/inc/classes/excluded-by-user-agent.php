<?php
/**
 * Excludes the current request from cache serving/generation based on the
 * visitor User-Agent header.
 *
 * @package FASTPIXEL
 */
namespace FASTPIXEL;

defined('ABSPATH') || exit;

if (!class_exists('FASTPIXEL\FASTPIXEL_Excluded_By_User_Agent')) {
    /**
     * User-Agent based cache exclusion rule.
     *
     * Compares HTTP_USER_AGENT against two internal registers and the
     * user-editable "fastpixel_user_agent_exclusions" option:
     *  - $safelist_user_agents: performance auditors that must ALWAYS receive
     *    the optimized cache (Lighthouse/PSI, GTmetrix, Pingdom, WebPageTest).
     *    A safelist hit short-circuits the check and returns false regardless
     *    of any exclusion entry.
     *  - $default_user_agents: crawlers, AI scrapers, SEO bots, social
     *    unfurlers and uptime probes that bypass optimization out of the box.
     *    With FASTPIXEL_DISABLE_BOT_BYPASS they get cached pages, but can't queue new ones.
     *  - The stored option value, one entry per line, appended to the
     *    default list at match time. Entries containing "*" are treated as
     *    wildcards; entries without "*" match as case-insensitive substrings.
     *
     * Singleton via get_instance(); constructor also assigns self::$instance.
     * The fastpixel/rest-api/excluded filter is intentionally NOT hooked
     * because during the optimizer callback the User-Agent belongs to the
     * service and not to the original visitor (see constructor comment).
     *
     * Hooks registered:
     *  - fastpixel/init/excluded                    (priority 11)
     *  - fastpixel/is_cache_request_allowed/excluded (priority 11)
     *
     * The file self-instantiates a single instance at the bottom on include.
     */
    class FASTPIXEL_Excluded_By_User_Agent
    {
        /** @var bool When true, debug messages are emitted via FASTPIXEL_Debug. */
        protected $debug = false;
        /** @var self|null Shared singleton instance. */
        public static $instance;
        /** @var FASTPIXEL_Functions Helper wrapper around WordPress option / sanitization APIs. */
        protected $functions;
        /** @var FASTPIXEL_Config_Model Cache-friendly option store used before WP is loaded. */
        protected $config;
        /**
         * Performance / scoring tools that must ALWAYS be served the optimized cache so their
         * measurements reflect the optimized page. They take precedence over every exclusion
         * entry below - default or user-defined - so they can never be accidentally bypassed.
         * Matched case-insensitively as a substring of the visitor User-Agent header.
         *
         * @var string[]
         */
        protected $safelist_user_agents = [
            'Lighthouse',  //Google PageSpeed Insights & Lighthouse (User-Agent contains "Chrome-Lighthouse")
            'PageSpeed',   //Google PageSpeed Insights ("Google-PageSpeed-Insights")
            'Page Speed',  //Google Page Speed Insights (spaced variant)
            'GTmetrix',
            'Pingdom',
            'PTST',        //WebPageTest
        ];
        /**
         * User agents that bypass optimization out of the box. Each entry is matched
         * case-insensitively against the visitor User-Agent header (substring match, or the
         * * character may be used as a wildcard). This list is intentionally NOT shown in the
         * plugin UI - users extend it through the "User-agent Exclusions" field.
         *
         * @var string[]
         */
        protected $default_user_agents = [
            //Search engine crawlers - index content server-side, no benefit from front-end optimization
            'Googlebot',          //Google (also covers Googlebot-Image, -News, -Video, -Mobile)
            'Bingbot',            //Microsoft Bing
            'msnbot',             //Microsoft (legacy)
            'Slurp',              //Yahoo
            'DuckDuckBot',        //DuckDuckGo
            'Baiduspider',        //Baidu
            'YandexBot',          //Yandex (specific token, so it won't match the Yandex Browser)
            'Sogou',              //Sogou
            'Exabot',             //Exalead
            'Applebot',           //Apple - Siri/Spotlight (also covers Applebot-Extended AI fetches)
            'PetalBot',           //Huawei Petal Search
            'SeznamBot',          //Seznam
            'Qwantify',           //Qwant
            'MojeekBot',          //Mojeek
            //AI crawlers / assistants - scrape content for training or answers, not real visitors
            'GPTBot',             //OpenAI (training)
            'ChatGPT',            //OpenAI - ChatGPT browsing (covers ChatGPT-User)
            'OAI-SearchBot',      //OpenAI - SearchGPT
            'ClaudeBot',          //Anthropic
            'Claude-Web',         //Anthropic (legacy)
            'anthropic-ai',       //Anthropic
            'PerplexityBot',      //Perplexity
            'Perplexity-User',    //Perplexity (user-initiated)
            'CCBot',              //Common Crawl (widely used for AI datasets)
            'GoogleOther',        //Google - non-search / AI & research crawler
            'Amazonbot',          //Amazon
            'Bytespider',         //ByteDance / TikTok
            'Meta-ExternalAgent', //Meta AI
            'FacebookBot',        //Meta - AI crawler (distinct from facebookexternalhit)
            'Diffbot',            //Diffbot
            'ImagesiftBot',       //Hive
            'Omgilibot',          //webz.io
            'YouBot',             //You.com
            'cohere-ai',          //Cohere
            'DuckAssistBot',      //DuckDuckGo AI
            'AI2Bot',             //Allen Institute for AI
            'Timpibot',           //Timpi
            'PanguBot',           //Huawei
            //Aggressive third-party SEO / backlink crawlers - high volume, would needlessly fill the optimization queue
            'AhrefsBot',
            'SemrushBot',
            'MJ12bot',
            'DotBot',
            'BLEXBot',
            'rogerbot',
            //Social / link-preview scrapers - fetch markup only, never execute JS, so optimization brings no benefit
            'facebookexternalhit',
            'Facebot',
            'Twitterbot',
            'LinkedInBot',
            'Pinterest',
            'Slackbot',
            'TelegramBot',
            'WhatsApp',
            'Discordbot',
            //Uptime / availability monitors - only check that the page responds
            'UptimeRobot',
            'StatusCake',
            'Site24x7',
        ];

        /**
         * Wires the exclusion filters and captures the singleton reference.
         */
        public function __construct()
        {
            self::$instance = $this;
            //initializing functions and config
            $this->functions = FASTPIXEL_Functions::get_instance();
            $this->config = FASTPIXEL_Config_Model::get_instance();
            /**
             * Hooking the two front-end gates so a matching visitor is neither served an optimized
             * page nor queued for optimization. The fastpixel/rest-api/excluded filter is
             * intentionally NOT hooked here: during the optimization service callback the
             * User-Agent header belongs to the service, not to the original visitor, so the
             * visitor agent can't be evaluated at that point.
             */
            add_filter('fastpixel/init/excluded', [$this, 'is_excluded'], 11, 2);
            add_filter('fastpixel/is_cache_request_allowed/excluded', [$this, 'is_excluded'], 11, 2);
        }

        /**
         * Returns the shared singleton instance, creating it if needed.
         *
         * @return self
         */
        public static function get_instance()
        {
            if (empty(self::$instance)) {
                self::$instance = new FASTPIXEL_Excluded_By_User_Agent();
            }
            return self::$instance;
        }

        /**
         * Filter callback that decides whether the current request must
         * bypass the cache based on the visitor User-Agent.
         *
         * Order of evaluation:
         *  1. Pass through the incoming $excluded when already true.
         *  2. Skip when no User-Agent header is present.
         *  3. Return false immediately when the User-Agent matches any
         *     $safelist_user_agents entry (auditors are always cached).
         *  4. Iterate the merged default + user-defined exclusion list;
         *     entries containing "*" are compiled to a case-insensitive
         *     regex, other entries fall back to a case-insensitive
         *     substring compare via stripos().
         *  5. Built-in bots (FASTPIXEL_DISABLE_BOT_BYPASS): not excluded,
         *     but the page is not queued for optimization.
         *
         * @param bool          $excluded Current exclusion status; short-circuits when already true.
         * @param FASTPIXEL_Url $url      URL wrapper for the current request (unused).
         * @return bool True when the User-Agent triggers an exclusion, false otherwise.
         */
        public function is_excluded($excluded, $url)
        {
            if ($excluded == true) {
                return $excluded;
            }
            if (empty($_SERVER['HTTP_USER_AGENT'])) {
                return false;
            }
            $user_agent = $this->functions->sanitize_text_field($_SERVER['HTTP_USER_AGENT']);
            if ($user_agent === '') {
                return false;
            }
            //Safelisted performance tools (e.g. Google PageSpeed Insights) are never excluded,
            //so they are always served the optimized cache and their scores reflect it.
            foreach ($this->safelist_user_agents as $safe) {
                if (stripos($user_agent, $safe) !== false) {
                    if ($this->debug) {
                        FASTPIXEL_Debug::log('Excluded By User Agent: safelisted, never excluded', $user_agent);
                    }
                    return false;
                }
            }
            foreach ($this->get_excluded_user_agents() as $pattern) {
                $pattern = trim($pattern);
                if ($pattern === '') {
                    continue;
                }
                if (strpos($pattern, '*') !== false) {
                    //regular expression match, for now we will support only * (mirrors page exclusions)
                    $regex = '/' . preg_replace('/\\\\?\*/i', '.*?', preg_quote($pattern, '/')) . '/i';
                    if (preg_match($regex, $user_agent)) {
                        if ($this->debug) {
                            FASTPIXEL_Debug::log('Excluded By User Agent regexp: agent', $user_agent);
                            FASTPIXEL_Debug::log('Excluded By User Agent regexp: pattern', $regex);
                        }
                        return true;
                    }
                } elseif (stripos($user_agent, $pattern) !== false) {
                    if ($this->debug) {
                        FASTPIXEL_Debug::log('Excluded By User Agent direct: agent', $user_agent);
                        FASTPIXEL_Debug::log('Excluded By User Agent direct: pattern', $pattern);
                    }
                    return true;
                }
            }
            //bots only get here with FASTPIXEL_DISABLE_BOT_BYPASS: serve them, but don't queue the page
            if (str_ireplace($this->default_user_agents, '', $user_agent) !== $user_agent) {
                add_action('fastpixel/shutdown', function () {
                    remove_action('fastpixel/shutdown', [FASTPIXEL_Cache::get_instance(), 'request_page_cache'], 20);
                }, 5);
            }
            return false;
        }

        /**
         * Merges the built-in $default_user_agents list (unless
         * FASTPIXEL_DISABLE_BOT_BYPASS) with entries stored in the
         * "fastpixel_user_agent_exclusions" option (one entry per line).
         * Falls back to FASTPIXEL_Config_Model when WordPress is not
         * yet loaded.
         *
         * @return string[] Ordered list of User-Agent patterns/substrings.
         */
        protected function get_excluded_user_agents(): array
        {
            if (function_exists('get_option')) {
                $raw = $this->functions->get_option('fastpixel_user_agent_exclusions', '');
            } else {
                $raw = $this->config->get_option('fastpixel_user_agent_exclusions');
            }

            $user_agents = defined('FASTPIXEL_DISABLE_BOT_BYPASS') && FASTPIXEL_DISABLE_BOT_BYPASS ? [] : $this->default_user_agents;
            //user agents contain spaces, so split on new lines only - one entry per line
            $rows = $this->functions->split_lines(trim((string) $raw));
            if (!is_array($rows)) {
                return $user_agents;
            }

            foreach ($rows as $row) {
                $row = trim((string) $row);
                if ($row === '') {
                    continue;
                }
                $user_agents[] = $row;
            }

            return $user_agents;
        }
    }
    new FASTPIXEL_Excluded_By_User_Agent();
}
