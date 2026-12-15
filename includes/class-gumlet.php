<?php
class Gumlet
{

    /**
     * The instance of the class.
     *
     * @var Gumlet
     */
    protected static $instance;

    /**
     * Plugin options
     *
     * @var array
     */
    protected $options = [];

    /**
     * Logger instance
     *
     * @var GumletLogger
     */
    protected $logger;

    /**
     * Buffer is started by plugin and should be ended on shutdown.
     *
     * @var bool
     */
    protected $buffer_started = false;

    /**
     * Signature expiry for this request.
     * false until resolved, null when no expiry is configured, otherwise a unix timestamp.
     *
     * @var int|null|false
     */
    protected $signed_url_expires_at = false;

    private $doingAjax = false;

    public static $excludedAjaxActions = array(
        // useyourdrive plugin exclude
        'useyourdrive-get-filelist',
        // wpdiscuz
        "wpdLoadMoreComments",
        "wpdVoteOnComment",
        "wpdSorting",
        "wpdAddComment",
        "wpdGetSingleComment",
        "wpdCheckNotificationType",
        "wpdRedirect",
        "wpdEditComment",
        "wpdSaveEditedComment",
        "wpdUpdateAutomatically",
        "wpdReadMore",
        "wpdShowReplies",
        "wpdMostReactedComment",
        "wpdHottestThread",
        "wpdGetInfo",
        "wpdGetActivityPage",
        "wpdGetSubscriptionsPage",
        "wpdGetFollowsPage",
        "wpdDeleteComment",
        "wpdCancelSubscription",
        "wpdCancelFollow",
        "wpdEmailDeleteLinks",
        "wpdGuestAction",
        "wpdStickComment",
        "wpdCloseThread",
        "wpdFollowUser",
        "wpdBubbleUpdate",
        "wpdAddInlineComment",
        "wpdGetLastInlineComments",
        "wpdGetInlineCommentForm",
        "wpdAddSubscription",
        "wpdUnsubscribe",
        "wpdUserRate",
        //Add Media popup     Image to editor              Woo product variations
        'query-attachments', 'send-attachment-to-editor', 'woocommerce_load_variations',
        //avia layout builder AJAX calls
        'avia_ajax_text_to_interface', 'avia_ajax_text_to_preview',
        //My Listing theme
        'mylisting_upload_file',
        //Oxygen stuff
        'ct_get_components_tree', 'ct_exec_code'
    );

    /**
     * Gumlet constructor.
     */
    public function __construct()
    {
        $this->options = get_option('gumlet_settings', []);

        $this->logger = GumletLogger::instance();

        $this->doingAjax = (function_exists("wp_doing_ajax") && wp_doing_ajax()) || (defined('DOING_AJAX') && DOING_AJAX);

        add_action('wp_head', [ $this, 'add_prefetch' ], 1);

        add_action('wp_enqueue_scripts', [$this, 'enqueue_script'], 1);

        //add_action('amp_post_template_data', [$this, 'replace_images_in_amp_instant_article'], 1);

        add_action('wp', [$this, 'init_ob'], 1);
    }

    public function enqueue_script()
    {
        if (!empty($this->options['cdn_link']) && $this->isWelcome() && $this->is_auto_resize_enabled()) {
            if (isset($this->options['external_cdn_link'])) {
                $external_cdn_host = parse_url($this->options['external_cdn_link'], PHP_URL_HOST);
            }

            wp_register_script(
                'gumlet-script',
                'https://cdn.jsdelivr.net/npm/gumlet.js@3.0/dist/main.global.js',
                array(),
                '3.0',
                true
            );
            wp_script_add_data('gumlet-script', 'async', true);
            wp_localize_script('gumlet-script', 'gumlet_wp_config', array(
              'gumlet_host' => parse_url($this->options['cdn_link'], PHP_URL_HOST),
              'current_host' => isset($external_cdn_host) ? $external_cdn_host : parse_url(home_url('/'), PHP_URL_HOST),
              'lazy_load' => (!empty($this->options['lazy_load'])) ? 1 : 0,
              'width_from_img' => get_option('gumlet_width_from_img') ? 1 : 0,
              'width_from_flex' => get_option('gumlet_width_from_flex') ? 1 : 0,
              'min_width' => get_option('gumlet_min_width') ? get_option('gumlet_min_width') : '',
              'auto_compress' => (!empty($this->options['auto_compress'])) ? 1 : 0,
              "auto_webp" => (!empty($this->options['server_webp'])) ? 1 : 0,
              'quality' => (!empty($this->options['quality'])) ? $this->options['quality'] : 80
            ));
            wp_enqueue_script('gumlet-script');
        }
    }

    protected function isWelcome()
    {
        // this check is for elementor gallery ajax requests which has action type of get_listings
        if(isset($_GET['action']) && $_GET['action'] == 'get_listings')
        {
            return true;
        }

        if (isset($_SERVER['HTTP_REFERER'])) {
            $admin = parse_url(admin_url());
            $referrer = parse_url($_SERVER['HTTP_REFERER']);
            //don't act on pages being customized (wp-admin/customize.php)
            if (isset($referrer['path']) && ($referrer['path'] === $admin['path'] . 'customize.php' || $referrer['path'] === $admin['path'] . 'post.php')) {
                return false;
            } elseif ($this->doingAjax && $admin['host'] == $referrer['host'] && strpos($referrer['path'], $admin['path']) === 0) {
                return false;
            }
        }
        $referrerPath = (isset($referrer['path']) ? $referrer['path'] : '');
        return !(
            is_feed()
             || strpos($_SERVER['REQUEST_URI'], "/feed/") !== false
             || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)
             || (defined('DOING_CRON') && DOING_CRON)
             || (defined('WP_CLI') && WP_CLI)
             || (isset($_GET['PageSpeed']) && $_GET['PageSpeed'] == 'off') || strpos($referrerPath, 'PageSpeed=off')
             ||  isset($_GET['fl_builder']) || strpos($referrerPath, '/?fl_builder') //sssh.... Beaver Builder is editing :)
             ||  isset($_GET['brizy-edit']) || strpos($referrerPath, '/?brizy-edit') //sssh.... Brizy Builder is editing :)
             ||  isset($_GET['brizy-edit-iframe']) || strpos($referrerPath, '/?brizy-edit-iframe') //sssh.... Brizy Builder is editing :)
             || (isset($_GET['tve']) && $_GET['tve'] == 'true') //Thrive Architect editor (thrive-visual-editor/thrive-visual-editor.php)
             || (isset($_GET['ct_builder']) && $_GET['ct_builder'] == 'true') //Oxygen Builder
             || (isset($_GET['action']) && $_GET['action'] == 'ct_render_shortcode') // oxygen templates
             || isset($_GET['gumlet_disable']) // able to disable for debug
             || (isset($_REQUEST['action']) && in_array($_REQUEST['action'], self::$excludedAjaxActions))
             || (is_admin() && function_exists("is_user_logged_in") && is_user_logged_in() && !$this->doingAjax)
        );
    }

    public function init_ob()
    {
        //test this,cdn_link checking in init_ob
        global $wp_query;
        $excluded_explode = explode("\n", $this->get_option("exclude_post_types"));
        foreach ($excluded_explode as $value) {
            $excluded_post_types[] = trim($value);
        }

        if (!empty($this->options['cdn_link']) && $this->isWelcome()) {
            if( (function_exists('amp_is_request') && amp_is_request()) || (isset($_GET['ia_markup']) && $_GET[ 'ia_markup' ]))
            {
                ob_start([$this, 'replace_images_in_amp_instant_article']);
            }
            else if(isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest')
            {   
                $this->logger->log("inside ajax req.",$_SERVER['HTTP_X_REQUESTED_WITH']);
                ob_start([$this, 'convert_json']);
            } 
            else if(!empty($wp_query->post) && in_array(get_post_type($wp_query->post), $excluded_post_types, true)){
                // excluded post types will not have gumlet-js enabled on them.
                ob_start([$this, 'replace_images_in_amp_instant_article']);
            } else{
                ob_start([$this, 'replace_images_in_content']);
            }
        }
    }

    /**
     * Plugin loader instance.
     *
     * @return Gumlet
     */
    public static function instance()
    {
        if (! isset(self::$instance)) {
            self::$instance = new self;
        }

        return self::$instance;
    }

    /**
     * Set a single option.
     *
     * @param string $key
     * @param mixed $value
     */
    public function set_option($key, $value)
    {
        $this->options[ $key ] = $value;
    }

    /**
     * Get a single option.
     *
     * @param  string $key
     * @param  mixed $default
     * @return mixed
     */
    public function get_option($key, $default = null)
    {
        return array_key_exists($key, $this->options) ? $this->options[$key] : $default;
    }

    /**
     * Auto Resize: placeholder + gumlet.js viewport sizing. When false, src is set to the Gumlet URL and gumlet.js is not loaded.
     * Signed URLs force this off, because Gumlet.js would change the query string after the signature is created.
     *
     * @return bool
     */
    protected function is_auto_resize_enabled()
    {
        if (!empty($this->options['signed_urls'])) {
            return false;
        }

        return (int) $this->get_option('auto_resize', 1) === 1;
    }

    /**
     * Unix timestamp written into signed URLs, or null when expiry is left blank.
     * One value is reused for every image on this request.
     *
     * @return int|null
     */
    protected function get_signed_url_expires()
    {
        if ($this->signed_url_expires_at !== false) {
            return $this->signed_url_expires_at;
        }

        $seconds = (int) $this->get_option('signed_url_expiry', 0);
        $this->signed_url_expires_at = $seconds > 0 ? time() + $seconds : null;

        return $this->signed_url_expires_at;
    }

    /**
     * Sign a Gumlet image URL when Signed URLs is enabled and a token is saved.
     *
     * @param string $url
     * @return string
     */
    protected function sign_image_url($url)
    {
        if (empty($this->options['signed_urls'])) {
            return $url;
        }

        $token = trim((string) $this->get_option('secure_token', ''));
        if ($token === '') {
            return $url;
        }

        return gumlet_sign_image_url($url, $token, $this->get_signed_url_expires());
    }

    /**
     * Override options from settings.
     * Used in unit tests.
     *
     * @param array $options
     */
    public function set_options($options)
    {
        $this->options = $options;
        $this->signed_url_expires_at = false;
    }

    /**
     * Modify image urls for attachments to use gumlet host.
     *
     * @param string $url
     *
     * @return string
     */
    public function replace_image_url($url)
    {
        if (! empty($this->options['cdn_link'])) {
            $parsed_url = parse_url($url);
            $cdn = parse_url($this->options['cdn_link']);
            $gumlet_host = isset($cdn['host']) ? $cdn['host'] : '';
            $on_gumlet = $gumlet_host !== '' && isset($parsed_url['host']) && strcasecmp($parsed_url['host'], $gumlet_host) === 0;
            //Check if image is hosted on current site url -OR- the CDN url specified. Using strpos because we're comparing the host to a full CDN url.
            //URLs already on the Gumlet host still need global params and a signature. Only priority images were signed before, because that path calls sign_image_url on its own.
            if (
                isset($parsed_url['host'], $parsed_url['path'])
                && ($on_gumlet
                || $parsed_url['host'] === parse_url(home_url('/'), PHP_URL_HOST) 
                || (isset($this->options['external_cdn_link']) && ! empty($this->options['external_cdn_link']) 
                && strpos($this->options['external_cdn_link'], $parsed_url['host']) !== false))
                && preg_match('/\.(jpg|jpeg|png|gif|svg|webp)$/i', $parsed_url['path'])
            ) 
            {
                if (!$on_gumlet) {
                    foreach ([ 'scheme', 'host', 'port' ] as $url_part){
                        if (isset($cdn[ $url_part ])) {
                            $parsed_url[ $url_part ] = $cdn[ $url_part ];
                        } else {
                            unset($parsed_url[ $url_part ]);
                        }
                    }
                    if (! empty($this->options['external_cdn_link'])) {
                        $cdn_path = parse_url($this->options['external_cdn_link'], PHP_URL_PATH);

                        if (isset($cdn_path, $parsed_url['path']) && $cdn_path !== '/' && ! empty($parsed_url['path'])) {
                            $parsed_url['path'] = str_replace($cdn_path, '', $parsed_url['path']);
                        }
                    }
                }
                $url = http_build_url($parsed_url);
                $url = add_query_arg($this->get_global_params(), $url);
                $url = $this->sign_image_url($url);
            }
        }
        return $url;
    }

    /**
     * Sign Gumlet image URLs that were not rebuilt as img src.
     * Covers links, data-srcset, and files already stored on the Gumlet host.
     *
     * @param string $content
     * @return string
     */
    protected function sign_unsigned_gumlet_urls($content)
    {
        if (empty($this->options['signed_urls']) || empty($this->options['cdn_link'])) {
            return $content;
        }
        if (trim((string) $this->get_option('secure_token', '')) === '') {
            return $content;
        }

        $gumlet_host = parse_url($this->options['cdn_link'], PHP_URL_HOST);
        if (!$gumlet_host) {
            return $content;
        }

        $pattern = '#https?://' . preg_quote($gumlet_host, '#') . '/[^"\'\s>]*?\.(?:jpe?g|png|gif|svg|webp)(?:\?[^"\'\s>]*)?#i';
        $count = 0;

        return preg_replace_callback($pattern, function ($match) use ($content) {
            $original = $match[0][0];
            $raw = html_entity_decode($original, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            // Always re-sign. A stored s can belong to an old token or an expiry that has already passed.
            $signed = $this->replace_image_url($raw);
            if ($signed === $raw) {
                return $original;
            }
            // style and script contents are not HTML-decoded, so &amp; would be sent to Gumlet as the parameter name.
            if ($this->html_offset_is_raw_text($content, $match[0][1])) {
                return $signed;
            }

            return str_replace('&', '&amp;', $signed);
        }, $content, -1, $count, PREG_OFFSET_CAPTURE);
    }

    /**
     * True when the offset sits inside a style or script element.
     *
     * @param string $content
     * @param int    $offset
     * @return bool
     */
    protected function html_offset_is_raw_text($content, $offset)
    {
        $before = substr($content, 0, (int) $offset);

        return $this->html_tag_is_open($before, 'style') || $this->html_tag_is_open($before, 'script');
    }

    /**
     * @param string $before
     * @param string $tag
     * @return bool
     */
    protected function html_tag_is_open($before, $tag)
    {
        $open = strripos($before, '<' . $tag);
        if ($open === false) {
            return false;
        }
        $close = strripos($before, '</' . $tag);

        return $close === false || $close < $open;
    }

    /**
     * Add a width and sign, the same way a priority image srcset candidate is built.
     * Signing is a no-op unless Signed URLs is on.
     *
     * @param string $url
     * @param int    $width
     * @return string
     */
    protected function url_with_width($url, $width)
    {
        $width = (int) $width;
        if ($width > 0) {
            $url = add_query_arg('w', $width, $url);
        }

        return $this->sign_image_url($url);
    }

    /**
     * Pixel width from a srcset descriptor. "768w" is 768. "2x" uses the image width when known.
     *
     * @param string $descriptor
     * @param int    $image_width
     * @return int
     */
    protected function srcset_descriptor_width($descriptor, $image_width = 0)
    {
        foreach (preg_split('/\s+/', trim((string) $descriptor)) as $token) {
            if (preg_match('/^(\d+)w$/i', $token, $match)) {
                return (int) $match[1];
            }
        }

        $image_width = (int) $image_width;
        if ($image_width <= 0) {
            return 0;
        }

        foreach (preg_split('/\s+/', trim((string) $descriptor)) as $token) {
            if (preg_match('/^(\d+(?:\.\d+)?)x$/i', $token, $match)) {
                return (int) round($image_width * (float) $match[1]);
            }
        }

        return 0;
    }

    /**
     * True when the URL is on the configured Gumlet host.
     *
     * @param string $url
     * @return bool
     */
    protected function is_gumlet_image_url($url)
    {
        if (empty($this->options['cdn_link'])) {
            return false;
        }
        $gumlet_host = parse_url($this->options['cdn_link'], PHP_URL_HOST);
        $host = parse_url($url, PHP_URL_HOST);

        return $gumlet_host && $host && strcasecmp($host, $gumlet_host) === 0;
    }

    /**
     * Rewrite each candidate in a srcset and keep its width or density descriptor.
     * A Gumlet candidate gets w from that descriptor, then is signed when Signed URLs is on.
     *
     * @param string $srcset
     * @param int    $image_width Used for density descriptors such as 2x.
     * @return string
     */
    protected function rewrite_srcset($srcset, $image_width = 0)
    {
        $rewritten = array();
        foreach (explode(',', $srcset) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (!preg_match('/^(\S+)(?:\s+(.*))?$/', $part, $candidate)) {
                $rewritten[] = $part;
                continue;
            }
            $url = $candidate[1];
            if (!parse_url($url, PHP_URL_HOST)) {
                $url = self::absoluteUrl($url);
            }
            $url = $this->replace_image_url($url);
            $descriptor = isset($candidate[2]) ? $candidate[2] : '';
            $width = $this->srcset_descriptor_width($descriptor, $image_width);
            if ($width > 0 && $this->is_gumlet_image_url($url)) {
                $url = $this->url_with_width($url, $width);
            }
            $rewritten[] = $url . ($descriptor !== '' ? ' ' . $descriptor : '');
        }

        return implode(', ', $rewritten);
    } 

    public function replace_wc_gallery_thumbs($matches) {
      $url = $this->absoluteUrl($matches[1]);
      $str = str_replace($matches[1], $this->replace_image_url($url) , $matches[0]);
      // $str = str_replace($matches[1], plugins_url('assets/images/pixel.png', __DIR__) . "#gumleturl=" . $url , $matches[0]);
      return $str;
    }

    private static function get_home_path()
    {
        if (function_exists('get_home_path')) {
            return \get_home_path();
        }

        return defined('ABSPATH') ? ABSPATH : '/';
    }

    private static function normalizePath($path)
    {
        $path = str_replace('\\', '/', $path);
        $is_absolute = ($path !== '' && $path[0] === '/');
        $parts = array();

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($parts);
            } else {
                $parts[] = $segment;
            }
        }

        $normalized = implode('/', $parts);
        return ($is_absolute ? '/' : '') . $normalized;
    }

    static function absoluteUrl($url, $cssPath = false) {
        $url = trim($url);
        $URI = parse_url($url);
        if(isset($URI['host']) && strlen($URI['host'])) {
            if(!isset($URI['scheme']) || !strlen($URI['scheme'])) {
                $url = (is_ssl() ? 'https' : 'http') . '://' . ltrim($url, '/');
            }
            return $url;
        } elseif(substr($url, 0, 1) === '/') {
            return home_url() . $url;
        } else {
            if($cssPath) {
                $homePath = self::get_home_path();
                if(strpos($cssPath, $homePath) !== false) {
                    $url = self::normalizePath($cssPath . $url);
                    return str_replace( $homePath, trailingslashit(get_home_url()), $url);
                }
                return $url;
            } else {
                global $wp;
                return trailingslashit(home_url($wp->request)) . $url;
            }
        }
    }

    /**
     * converting json .
     *
     * @param $content
     *
     * @return 
     */
    public function convert_json($content){
        $obj=json_decode($content);
        $this->logger->log("json object.",$obj);
        if($obj && property_exists($obj, 'html')) {   
            $obj->html=$this->replace_images_in_content($obj->html);
            $this->logger->log("converted.",$obj->html);
            return json_encode($obj);
        } else {
            return $content;
        }
    }

    /**
     * Modify image urls in content to use gumlet host.
     *
     * @param $content
     *
     * @return string
     */
    public function replace_images_in_amp_instant_article($content)
    {
        $gumlet_host = parse_url($this->options['cdn_link'], PHP_URL_HOST);

        if (isset($this->options['external_cdn_link'])) {
            $external_cdn_host = parse_url($this->options['external_cdn_link'], PHP_URL_HOST);
        }   
        $going_to_be_replaced_host = isset($external_cdn_host) ?  $external_cdn_host : parse_url(home_url('/'), PHP_URL_HOST);

        // replacing img src in amp-img tag.
        if (preg_match_all('/<amp-img\s[^>]*src=([\"\']??)([^\" >]*?)\1[^>]*>/iU', $content, $matches, PREG_PATTERN_ORDER)) {
            $this->logger->log("amp-img src",$matches);
            $content = $this->replace_in_amp_src($matches,$content,$gumlet_host,$going_to_be_replaced_host);
        }

        // replacing img srcset in amp-img tag.
        if (preg_match_all('/<amp-img\s[^>]*srcset=([\"\']??)([^\">]*?)\1[^>]*>/iU', $content, $matches, PREG_PATTERN_ORDER)) {
            $this->logger->log("amp-img srcset",$matches);
            $content = $this->replace_in_amp_srcset($matches,$content,$gumlet_host,$going_to_be_replaced_host);
        }

        // replacing img src in img tag.
        if (preg_match_all('/<img\s[^>]*src=([\"\']??)([^\" >]*?)\1[^>]*>/iU', $content, $matches, PREG_PATTERN_ORDER)) {
            $this->logger->log("img src",$matches);
            $content = $this->replace_in_amp_src($matches,$content,$gumlet_host,$going_to_be_replaced_host);
        }

        // replacing img srcset in img tag.
        if (preg_match_all('/<img\s[^>]*srcset=([\"\']??)([^\">]*?)\1[^>]*>/iU', $content, $matches, PREG_PATTERN_ORDER)) {
            $this->logger->log("img srcset",$matches);
            $content = $this->replace_in_amp_srcset($matches,$content,$gumlet_host,$going_to_be_replaced_host);
        }
        return $this->sign_unsigned_gumlet_urls($content);
    }

    /**
     * Modify image urls in content to use gumlet host.
     *
     * @param $content
     *
     * @return string
     */
    public function replace_images_in_content($content)
    {

        $excluded_urls = explode("\n", $this->get_option("exclude_images"));
        $excluded_urls = array_map('trim', $excluded_urls);
        // Added null to apply filters wp_get_attachment_url to improve compatibility with https://en-gb.wordpress.org/plugins/amazon-s3-and-cloudfront/ - does not break wordpress if the plugin isn't present.

        $gumlet_host = parse_url($this->options['cdn_link'], PHP_URL_HOST);
        if (isset($this->options['external_cdn_link'])) {
            $external_cdn_host = parse_url($this->options['external_cdn_link'], PHP_URL_HOST);
        }
        
        $going_to_be_replaced_host = isset($external_cdn_host) ?  $external_cdn_host : parse_url(home_url('/'), PHP_URL_HOST);
        // this is bad hack for working with S3 hosts without region name in-built. unhack it later
        $is_s3_host = false;

        if (strpos($going_to_be_replaced_host, 'amazonaws.com') !== false) {
            $s3_host_array = explode(".", $going_to_be_replaced_host);
            if(count($s3_host_array) == 5) {
            // this is an s3 host with region name in-built
            $is_s3_host = true;
            }
        }
        $this->logger->log("Processing content:". $content);
        // Auto Resize moves src to data-gmsrc and drops srcset for Gumlet.js.
        // With Auto Resize off, src stays put and an existing srcset is rewritten and signed.
        if (preg_match_all('/<img\s[^>]*src=([\"\']??)([^\" >]*?)\1[^>]*>/iU', $content, $matches, PREG_PATTERN_ORDER)) {
            $content = $this->replace_src_in_imgtag($matches, $content, $gumlet_host, $going_to_be_replaced_host, $excluded_urls, $is_s3_host);
        }

        // Source srcset: Gumlet.js reads data-srcset. With Auto Resize off, keep a real srcset and sign each candidate.
        if (preg_match_all('/<source\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i', $content, $matches)) {
            $content = $this->replace_srcset_in_source($matches,$content);
        }

        // replace wordpress thumbnails
        $content = preg_replace_callback(
            '/\<div[^\<\>]*?\sdata-thumb(?:nail|)\=(?:\"|\')(.+?)(?:\"|\')(?:.+?)\>/s',
            array($this, 'replace_wc_gallery_thumbs'),
            $content
        );

        // this replaces background URLs on any tags with data-bg
        $content_length = strlen($content);
        $sublength = 25000;
        $final_matches = array();
        for ($i=0; $i < $content_length; $i += $sublength) { 
            $subcontent = substr($content, $i, $sublength);
            $num_matches = preg_match_all('~\bstyle=(\'|")(((?!style).)*?)background(-image)?\s*:(.*?)url\(\s*(\'|")?(?<image>.*?)\3?\s*\);?~i', $subcontent, $matches);
            if ($num_matches) {
                $final_matches = array_merge($final_matches, $matches[0]);
            }
        }
        $content = $this->replace_src_in_style($final_matches,$content,$going_to_be_replaced_host,$gumlet_host,$excluded_urls);
        
        $content_length = strlen($content);
        $final_matches = array();
        // we now replace all backgrounds in <style> tags...
        for ($i=0; $i < $content_length; $i += $sublength) { 
            $subcontent = substr($content, $i, $sublength);
            $num_matches = preg_match_all('~\bbackground(-image)?\s*:(.*?)url\(\s*(\'|")?(?<image>.*?)\3?\s*\);?~i', $subcontent, $matches);
            if ($num_matches) {
                $final_matches = array_merge($final_matches, $matches[0]);
            }
        }
        $content = $this->replace_src_in_css($final_matches,$content,$going_to_be_replaced_host,$gumlet_host,$excluded_urls);

        return $this->sign_unsigned_gumlet_urls($content);
    }

    /**
     * Add tag to dns prefetch cdn host
     */
    public function add_prefetch()
    {
        if (! empty($this->options['cdn_link'])) {
            $gumlet_host = parse_url($this->options['cdn_link'], PHP_URL_HOST);
            printf(
                '<link rel="dns-prefetch" href="%s"/>',
                esc_attr('https://' . $gumlet_host)
            );
        }
    }

    /**
     * Returns a array of global parameters to be applied in all images,
     * according to plugin's settings.
     *
     * @return array Global parameters to be appened at the end of each img URL.
     */
    protected function get_global_params()
    {
        $params = [];

        if (! empty($this->options['quality'])) {
            $params["quality"] = $this->options['quality'];
        }
        // if ( ! empty ( $this->options['auto_enhance'] ) ) {
        //  array_push( $auto, 'enhance' );
        // }
        if (! empty($this->options['auto_compress'])) {
            $params["compress"] = "true";
        }
        return $params;
    }

    protected function unparse_url($parsed_url)
    {
        $scheme   = isset($parsed_url['scheme']) ? $parsed_url['scheme'] . '://' : '';
        $host     = isset($parsed_url['host']) ? $parsed_url['host'] : '';
        $port     = isset($parsed_url['port']) ? ':' . $parsed_url['port'] : '';
        $user     = isset($parsed_url['user']) ? $parsed_url['user'] : '';
        $pass     = isset($parsed_url['pass']) ? ':' . $parsed_url['pass']  : '';
        $pass     = ($user || $pass) ? "$pass@" : '';
        $path     = isset($parsed_url['path']) ? $parsed_url['path'] : '';
        $query    = isset($parsed_url['query']) ? '?' . $parsed_url['query'] : '';
        $fragment = isset($parsed_url['fragment']) ? '#' . $parsed_url['fragment'] : '';
        return "$scheme$user$pass$host$port$path$query$fragment";
    }
    
    /**
     * Replace src tag with datagm-src in IMGtag and removing srcset.
     *
     * @param  array $matches
     * @param  string $content
     * @param  string $gumlet_host
     * @param  string $going_to_be_replaced_host
     * @param  array  $excluded_urls
     * @param  bool   $is_s3_host
     * @return string
     */
    public function replace_src_in_imgtag($matches, $content, $gumlet_host, $going_to_be_replaced_host, $excluded_urls, $is_s3_host = false)
    {
        $this->logger->log("Matched regex:", $matches);
        foreach ($matches[0] as $unconverted_img_tag) {
            $this->logger->log('Processing img: ' . $unconverted_img_tag);
            
            try {
                $doc = new DOMDocument();
                $img_tag = $this->convert_to_utf($unconverted_img_tag);
                
                // Suppress warnings during HTML parsing
                libxml_use_internal_errors(true);
                $doc->loadHTML($img_tag, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
                libxml_clear_errors();
                
                $imageTags = $doc->getElementsByTagName('img');

                if ($imageTags->length === 0) {
                    $this->logger->log("No img tag found in HTML");
                    continue;
                }
                $imageTag = $imageTags[0];
                
                $src = $imageTag->getAttribute('src');
                if (!$src) {
                    $src = $imageTag->getAttribute('data-src');
                }
                if (!$src) {
                    $src = $imageTag->getAttribute('data-large_image');
                }

                if (substr($src, 0, 3) === "{%=") {
                    $this->logger->log("Skipping due to template {%= url");
                    continue;
                }

                if (strpos($imageTag->getAttribute('class'), "hidden") !== false) {
                    $imageTag->setAttribute("data-gmlazy", 'false');
                }

                // fetchpriority=high (LCP) images are rewritten server-side with a
                // responsive srcset so they get resized without waiting for gumlet.js.
                $is_priority = strpos($imageTag->getAttribute('fetchpriority'), "high") !== false;

                if (in_array($src, $excluded_urls) || ($is_priority && !$this->get_option("optimize_priority_images"))) {
                    $imageTag->setAttribute("data-gumlet", 'false');
                    $new_img_tag = $doc->saveHTML($imageTag);
                    $content = str_replace($unconverted_img_tag, $new_img_tag, $content);
                    $this->logger->log("Skipping due to excluded URL");
                    continue;
                }

                if (strpos($src, ';base64,') !== false || strpos($src, 'data:image/svg+xml') !== false) {
                    $this->logger->log("Skipping due to data URL");
                    continue;
                }

                if (strpos(stripcslashes($src), '"') !== false) {
                    continue;
                }

                preg_match_all('/-\d+x\d+(?=\.(jpg|jpeg|png|gif|svg))/i', $src, $size_matches, PREG_PATTERN_ORDER);
                if ($size_matches[0] && strlen($size_matches[0][0]) > 4 && $this->get_option("original_images")) {
                    $src = preg_replace('/-\d+x\d+(?=\.(jpg|jpeg|png|gif|svg))/i', '', $src);
                }

                $current_host = parse_url($src, PHP_URL_HOST);

                if (strpos($current_host, "amazonaws.com") !== false) {
                    $current_host_array = explode(".", $current_host);
                    if (count($current_host_array) == 4 && $is_s3_host) {
                        $parsed_url = parse_url($src);
                        $parsed_url['host'] = $going_to_be_replaced_host;
                        $src = $this->unparse_url($parsed_url);
                    }
                }

                if (parse_url($src, PHP_URL_HOST) == $going_to_be_replaced_host || parse_url($src, PHP_URL_HOST) == $gumlet_host || !parse_url($src, PHP_URL_HOST)) {
                    $gumlet_url = $this->replace_image_url($src);
                    $auto_resize_on = $this->is_auto_resize_enabled();

                    if ($is_priority) {
                        $this->set_priority_image_attributes($imageTag, $gumlet_url);
                        $new_img_tag = $doc->saveHTML($imageTag);
                        $content = str_replace($unconverted_img_tag, $new_img_tag, $content);
                        continue;
                    }

                    if ($auto_resize_on) {
                        $imageTag->setAttribute("data-gmsrc", $gumlet_url);
                        $imageTag->setAttribute("src", $this->get_placeholder_src($imageTag));
                        $imageTag->removeAttribute("srcset");
                        $imageTag->removeAttribute("data-srcset");
                        $imageTag->removeAttribute("data-lazy-srcset");
                    } else {
                        $imageTag->setAttribute("src", $gumlet_url);
                        $imageTag->removeAttribute("data-gmsrc");
                        $this->keep_srcset($imageTag);
                    }
                    $imageTag->removeAttribute("data-src");
                    $imageTag->removeAttribute("data-lazy-src");
                    
                    if ($auto_resize_on && strpos($imageTag->getAttribute("class"), "wp-post-image") !== false && $imageTag->getAttribute("data-large_image_width") != '') {
                        $imageTag->setAttribute("data-src", $gumlet_url);
                    }

                    $this->set_native_lazy_load($imageTag);

                    $new_img_tag = $doc->saveHTML($imageTag);
                    $this->logger->log('New img tag: ' . $new_img_tag);
                    $content = str_replace($unconverted_img_tag, $new_img_tag, $content);
                } else {
                    if ($is_priority) {
                        $imageTag->setAttribute("data-gumlet", 'false');
                        $new_img_tag = $doc->saveHTML($imageTag);
                        $content = str_replace($unconverted_img_tag, $new_img_tag, $content);
                    }
                    $this->logger->log("Skipping due to mismatched host to be replaced.");
                }
            } catch (Exception $e) {
                $this->logger->log("Error processing image tag: " . $e->getMessage());
                continue;
            }
        }
        return $content;
    }

    /**
     * Give a priority (LCP) image a real Gumlet src plus a width-based srcset,
     * so the browser picks a right-sized image without waiting for gumlet.js.
     *
     * @param DOMElement $imageTag
     * @param string     $gumlet_url
     */
    protected function set_priority_image_attributes($imageTag, $gumlet_url)
    {
        $max_width = (int) $imageTag->getAttribute('width');
        $max_width = $max_width > 0 ? $max_width * 2 : 2560;

        $srcset = [];
        foreach ([320, 480, 640, 768, 1024, 1280, 1536, 1920, 2560] as $w) {
            if ($w > $max_width) {
                break;
            }
            $srcset[] = $this->url_with_width($gumlet_url, $w) . ' ' . $w . 'w';
        }

        $imageTag->setAttribute("src", $this->url_with_width($gumlet_url, min(1280, $max_width)));
        if ($srcset) {
            $imageTag->setAttribute("srcset", implode(', ', $srcset));
            if (!$imageTag->getAttribute('sizes')) {
                $imageTag->setAttribute("sizes", '100vw');
            }
        }
        $imageTag->setAttribute("data-gumlet", 'false');
        $imageTag->removeAttribute("data-gmsrc");
        $imageTag->removeAttribute("data-src");
        $imageTag->removeAttribute("data-srcset");
        $imageTag->removeAttribute("data-lazy-srcset");
        $imageTag->removeAttribute("data-lazy-src");
    }

    /**
     * Browser lazy load for rewritten images. Priority images are handled earlier
     * and keep their existing loading behavior. An existing loading attribute is left as-is.
     * data-gmlazy="false" (including a class that contains "hidden") means load now.
     *
     * @param DOMElement $imageTag
     */
    protected function set_native_lazy_load($imageTag)
    {
        if (empty($this->options['lazy_load'])) {
            return;
        }
        if ($imageTag->hasAttribute('loading')) {
            return;
        }
        if ($imageTag->getAttribute('data-gmlazy') === 'false') {
            return;
        }
        $imageTag->setAttribute('loading', 'lazy');
    }

    /**
     * Keep a real srcset when Gumlet.js is not loaded. Each Gumlet candidate gets w from its descriptor and is signed.
     * A data-srcset or data-lazy-srcset is promoted when the tag has no srcset of its own.
     *
     * @param DOMElement $imageTag
     */
    protected function keep_srcset($imageTag)
    {
        $srcset = $imageTag->getAttribute('srcset');
        if ($srcset === '') {
            $srcset = $imageTag->getAttribute('data-srcset');
        }
        if ($srcset === '') {
            $srcset = $imageTag->getAttribute('data-lazy-srcset');
        }

        if ($srcset !== '') {
            $rewritten = $this->rewrite_srcset($srcset, (int) $imageTag->getAttribute('width'));
            if ($rewritten !== '') {
                $imageTag->setAttribute('srcset', $rewritten);
            } else {
                $imageTag->removeAttribute('srcset');
            }
        }

        $imageTag->removeAttribute('data-srcset');
        $imageTag->removeAttribute('data-lazy-srcset');
    }

    /**
     * Transparent SVG placeholder with the image's own aspect ratio, so layout
     * (e.g. masonry grids) is correct before gumlet.js swaps in the real image.
     * Falls back to the 1x1 pixel when the option is off or width/height are unknown.
     *
     * @param DOMElement $imageTag
     * @return string
     */
    protected function get_placeholder_src($imageTag)
    {
        if (!$this->get_option("aspect_ratio_placeholder")) {
            return plugins_url('assets/images/pixel.png', __DIR__);
        }
        $width = (int) $imageTag->getAttribute('width');
        $height = (int) $imageTag->getAttribute('height');
        if ($width > 0 && $height > 0) {
            return "data:image/svg+xml,%3Csvg%20xmlns='http://www.w3.org/2000/svg'%20viewBox='0%200%20" . $width . "%20" . $height . "'%3E%3C/svg%3E";
        }
        return plugins_url('assets/images/pixel.png', __DIR__);
    }

    /**
     * Replace srcset in source.
     *
     * @param  array $matches
     * @param  string $content
     * @return string
     */
    public function replace_srcset_in_source($matches,$content) {
        foreach ($matches[0] as $unconverted_img_tag) {
            $doc = new DOMDocument();
            $source_tag = $this->convert_to_utf($unconverted_img_tag);
            //write function to remove srcset for img and this function.
            @$doc->loadHTML($source_tag);
            $sourceTag = $doc->getElementsByTagName('source');

            if($sourceTag->length > 0){
                $sourceTag = $sourceTag[0];
                $src = $sourceTag->getAttribute('srcset');
                if ($src === '' && !$this->is_auto_resize_enabled()) {
                    $src = $sourceTag->getAttribute('data-srcset');
                }
                if ($src === '') {
                    continue;
                }
                if (!$this->is_auto_resize_enabled()) {
                    $sourceTag->setAttribute("srcset", $this->rewrite_srcset($src, (int) $sourceTag->getAttribute('width')));
                    $sourceTag->removeAttribute("data-srcset");
                } else {
                    $sourceTag->removeAttribute("srcset");
                    $sourceTag->setAttribute("data-srcset", $src);
                }
                $new_source_tag = $doc->saveHTML($sourceTag);
                $content = str_replace($unconverted_img_tag, $new_source_tag, $content);
            }
        }
        return $content;
    }

    /**
     * Replace background src in source.
     *
     * @param  array $matches
     * @param  string $content
     * @param  string $going_to_be_replaced_host
     * @param  string $gumlet_host
     * @param  string $excluded_urls
     * @return string
     */
    public function replace_src_in_style($matches,$content,$going_to_be_replaced_host,$gumlet_host,$excluded_urls) {
        foreach ($matches as $match) {
            preg_match('~\bbackground(-image)?\s*:(.*?)url\(\s*(\'|")?(?<image>.*?)\3?\s*\);?~i', $match, $bg);
            if (strpos($bg['image'], ';base64,') !== false || strpos($bg['image'], 'data:image/svg+xml') !== false) {
                // does not process data URL.
                continue;
            }
            if (parse_url($bg[4], PHP_URL_HOST) == $going_to_be_replaced_host || parse_url($bg[4], PHP_URL_HOST) == $gumlet_host) {
                if (in_array($bg['image'], $excluded_urls)) {
                    // don't process excluded URLs
                    continue;
                }
                $original_bg = $bg['image'];
                preg_match_all('/-\d+x\d+(?=\.(jpg|jpeg|png|gif|svg))/i', $bg['image'], $size_matches);
                if ($size_matches[0] && strlen($size_matches[0][0]) > 4  && $this->get_option("original_images")) {
                    $bg['image'] = preg_replace('/-\d+x\d+(?=\.(jpg|jpeg|png|gif|svg))/i', '', $bg['image']);
                }
                // Gumlet.js reads data-bg. With Auto Resize off (including Signed URLs), keep a real CSS url so the background still loads and can be signed.
                if (!$this->is_auto_resize_enabled()) {
                    $bg['image'] = $this->replace_image_url($bg['image']);
                    $final_bg_style = str_replace($original_bg, $bg['image'], $match);
                    $content = str_replace(array($match.';', $match), array($final_bg_style, $final_bg_style), $content);
                    continue;
                }
                $bg_less_match = str_replace($bg[0], '', $match);
                $data_match = 'data-bg="'.$bg['image'].'" '.$bg_less_match;
                $content = str_replace(array($match.';', $match), array( $data_match, $data_match), $content);
            }
        }
        return $content;
    }

    /**
     * Replace background src in css.
     *
     * @param  array $matches
     * @param  string $content
     * @param  string $going_to_be_replaced_host
     * @param  string $gumlet_host
     * @param  string $excluded_urls
     * @return string
     */
    public function replace_src_in_css($matches,$content,$going_to_be_replaced_host,$gumlet_host,$excluded_urls) {
        foreach ($matches as $match) {
            preg_match('~\bbackground(-image)?\s*:(.*?)url\(\s*(\'|")?(?<image>.*?)\3?\s*\);?~i', $match, $bg);
            $original_bg = $bg['image'];
            if (strpos($bg['image'], ';base64,') !== false || strpos($bg['image'], 'data:image/svg+xml') !== false) {
                // does not process data URL.
                continue;
            }

            if (in_array($original_bg, $excluded_urls)) {
                // don't process excluded URLs
                continue;
            }

            if (parse_url($bg[4], PHP_URL_HOST) == $going_to_be_replaced_host) {
                preg_match_all('/-\d+x\d+(?=\.(jpg|jpeg|png|gif|svg))/i', $bg['image'], $size_matches);
                if ($size_matches[0] && strlen($size_matches[0][0]) > 4  && $this->get_option("original_images")) {
                    $bg['image'] = preg_replace('/-\d+x\d+(?=\.(jpg|jpeg|png|gif|svg))/i', '', $bg['image']);
                }
                $bg['image'] = $this->replace_image_url($bg['image']);
                $final_bg_style = str_replace($original_bg, $bg['image'], $match);
                $content = str_replace(array($match.';', $match), array( $final_bg_style, $final_bg_style), $content);
            }
        }
        return $content;
    }

    /**
     * Prepare a matched tag for DOMDocument::loadHTML.
     *
     * Declares UTF-8 so libxml does not read alt/title bytes as ISO-8859-1.
     * Do not entity-encode the whole fragment: htmlspecialchars turns `<img` into `&lt;img`,
     * so libxml never produces an img node (getElementsByTagName('img') stays empty).
     *
     * @param  string $unconverted_img_tag
     * @return string
     */
    public function convert_to_utf($unconverted_img_tag) {
        return gumlet_prepare_html_fragment_for_dom($unconverted_img_tag);
    }

    /**
     * Replace src in AMP request.
     * For AMP and IMG tag.
     * @param  array $matches
     * @param  string $content
     * @param  string $gumlet_host
     * @param  string $going_to_be_replaced_host
     * @return string
     */
    public function replace_in_amp_src($matches,$content,$gumlet_host,$going_to_be_replaced_host){
        
        for ($i=0; $i < count($matches[0]); $i++) {
            $amp_img_tag=$matches[0][$i];
            $src=$matches[2][$i];

            if (strpos($src, ';base64,') !== false || strpos($src, 'data:image/svg+xml') !== false) {
                // does not process data URL.
                $this->logger->log("Skipping due to data URL");
                continue;
            }

            if (parse_url($src, PHP_URL_HOST) == $going_to_be_replaced_host || parse_url($src, PHP_URL_HOST) == $gumlet_host || !parse_url($src, PHP_URL_HOST)) {
                $newsrc = $this->replace_image_url($src);
                $new_img_tag = str_replace($src, $newsrc ,$amp_img_tag);
                $content = str_replace($amp_img_tag, $new_img_tag, $content);
            }
            else{
                $this->logger->log("Skipping due to mismatched host to be replaced.");
            }
        }
        return $content;
    }

    /**
     * Replace srcset in AMP request.
     * For AMP and IMG tag.
     * @param  array $matches
     * @param  string $content
     * @param  string $gumlet_host
     * @param  string $going_to_be_replaced_host
     * @return string
     */
    public function replace_in_amp_srcset($matches,$content,$gumlet_host,$going_to_be_replaced_host){
        for ($i=0; $i < count($matches[0]) ; $i++) {
            $amp_img_tag=$matches[0][$i];

            $src_and_sizes=explode(",",$matches[2][$i]);

            for ($j=0; $j < count($src_and_sizes) ; $j++) {
                $src_sizes_array=explode(" ",trim($src_and_sizes[$j]));
                $src=trim($src_sizes_array[0]);

                if (strpos($src, ';base64,') !== false || strpos($src, 'data:image/svg+xml') !== false)
                {
                    // does not process data URL.
                    $this->logger->log("Skipping due to data URL");
                    continue;
                }

                if (parse_url($src, PHP_URL_HOST) == $going_to_be_replaced_host || parse_url($src, PHP_URL_HOST) == $gumlet_host || !parse_url($src, PHP_URL_HOST)) {
                    $newsrc = $this->replace_image_url($src);
                    $descriptor = trim(implode(' ', array_slice($src_sizes_array, 1)));
                    $width = $this->srcset_descriptor_width($descriptor);
                    if ($width > 0 && $this->is_gumlet_image_url($newsrc)) {
                        $newsrc = $this->url_with_width($newsrc, $width);
                    }
                    $src_sizes_array[0]=$newsrc;
                }
                else{
                    $this->logger->log("Skipping due to mismatched host to be replaced.");
                }
                $src_and_sizes[$j] = join(" ", $src_sizes_array);
            }
            $new_img_tag = str_replace($matches[2][$i], join(", ", $src_and_sizes) ,$amp_img_tag);
            $content = str_replace($amp_img_tag, $new_img_tag, $content);
        }
        return $content;
    }
        
}
Gumlet::instance();
