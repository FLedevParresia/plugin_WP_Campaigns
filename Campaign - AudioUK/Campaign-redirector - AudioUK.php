<?php
/**
 * Plugin Name: Campaigns Redirector (Matomo-safe)
 * Description: Intercepte la page /campaigns, envoie un hit Matomo (pk_*) puis redirige côté navigateur vers ?target=… après un court délai. HTTPS uniquement. Modes "stealth" (invisible) ou "logo" (logo animé, sans texte). Réglages dans Réglages > Campaigns Redirector.
 * Version: 1.5.0
 * Author: FLegDevFr
 * License: GPL-2.0+
 */

if (!defined('ABSPATH')) { exit; }

class Campaigns_Redirector_PageOnly {
	const PAGE_SLUG = 'campaigns';
	const OPT_KEY   = 'crms_options'; // Campaigns Redirector Matomo Safe

	public static function instance() {
		static $inst = null; return $inst ?: $inst = new self();
	}

	private function __construct() {
		// Devancer d'éventuelles redirections d'autres plugins
		add_action('template_redirect', [$this, 'maybe_intercept'], 0);

		// Réglages admin
		add_action('admin_menu', [$this, 'register_menu']);
		add_action('admin_init', [$this, 'register_settings']);
		register_activation_hook(__FILE__, [__CLASS__, 'activate']);
	}

	public static function activate() {
		$defaults = [
			'matomo_url' => 'https://matomo.parresia.fr/',
			'site_id'    => '5',
			'mode'       => 'logo', // 'logo' ou 'stealth'
			'logo_url'   => '',
		];
		$existing = get_option(self::OPT_KEY);
		if (!is_array($existing)) update_option(self::OPT_KEY, $defaults, false);
	}

	public function register_menu() {
		add_options_page(
			'Campaigns Redirector',
			'Campaigns Redirector',
			'manage_options',
			'crms-settings',
			[$this, 'render_settings_page']
		);
	}

	public function register_settings() {
		register_setting(self::OPT_KEY, self::OPT_KEY, [$this, 'sanitize_options']);

		add_settings_section('crms_main', 'Paramètres par défaut', function() {
			echo '<p>Configurer les valeurs utilisées par la page <code>/campaigns</code> pour envoyer le hit Matomo avant redirection.</p>';
		}, 'crms-settings');

		add_settings_field('matomo_url', 'URL Matomo', function() {
			$opt = $this->get_options();
			echo '<input type="url" name="'.self::OPT_KEY.'[matomo_url]" value="'.esc_attr($opt['matomo_url']).'" class="regular-text" placeholder="https://matomo.exemple.fr/">';
			echo '<p class="description">Doit commencer par <code>https://</code> et se terminer par <code>/</code> (ex: https://matomo.parresia.fr/)</p>';
		}, 'crms-settings', 'crms_main');

		add_settings_field('site_id', 'ID site', function() {
			$opt = $this->get_options();
			echo '<input type="number" min="1" step="1" name="'.self::OPT_KEY.'[site_id]" value="'.esc_attr($opt['site_id']).'" class="small-text">';
		}, 'crms-settings', 'crms_main');

		add_settings_field('mode', 'Mode d\'affichage', function() {
			$opt = $this->get_options();
			$mode = $opt['mode'];
			echo '<label><input type="radio" name="'.self::OPT_KEY.'[mode]" value="logo" '.checked($mode,'logo',false).'> Logo animé (sans texte)</label><br>';
			echo '<label><input type="radio" name="'.self::OPT_KEY.'[mode]" value="stealth" '.checked($mode,'stealth',false).'> Stealth (invisible)</label>';
		}, 'crms-settings', 'crms_main');

		add_settings_field('logo_url', 'URL du logo', function() {
			$opt = $this->get_options();
			echo '<input type="url" name="'.self::OPT_KEY.'[logo_url]" value="'.esc_attr($opt['logo_url']).'" class="regular-text" placeholder="https://.../logo.svg">';
			echo '<p class="description">Optionnel. Si laissé vide, le plugin utilisera le <em>custom logo</em> du thème.</p>';
		}, 'crms-settings', 'crms_main');
	}

	public function sanitize_options($input) {
		$out = $this->get_options();
		if (isset($input['matomo_url'])) {
			$url = trim($input['matomo_url']);
			if ($url && !preg_match('#^https://#i', $url)) add_settings_error(self::OPT_KEY,'matomo_url','L\'URL Matomo doit commencer par https://');
			if ($url && substr($url,-1) !== '/') $url .= '/';
			$out['matomo_url'] = esc_url_raw($url);
		}
		if (isset($input['site_id'])) {
			$site = preg_replace('/\D+/','', (string)$input['site_id']);
			$out['site_id'] = $site ?: '1';
		}
		if (isset($input['mode'])) {
			$mode = in_array($input['mode'], ['logo','stealth'], true) ? $input['mode'] : 'logo';
			$out['mode'] = $mode;
		}
		if (isset($input['logo_url'])) {
			$out['logo_url'] = esc_url_raw(trim($input['logo_url']));
		}
		return $out;
	}

	public function render_settings_page() {
		if (!current_user_can('manage_options')) return;
		echo '<div class="wrap"><h1>Campaigns Redirector</h1><form method="post" action="options.php">';
		settings_fields(self::OPT_KEY);
		do_settings_sections('crms-settings');
		submit_button();
		echo '</form></div>';
	}

	private function get_options() {
		$defaults = [
			'matomo_url' => 'https://matomo.parresia.fr/',
			'site_id'    => '5',
			'mode'       => 'logo',
			'logo_url'   => '',
		];
		$opt = get_option(self::OPT_KEY, []);
		if (!is_array($opt)) $opt = [];
		return wp_parse_args($opt, $defaults);
	}

	public function maybe_intercept() {
		if (!function_exists('is_page') || !is_page(self::PAGE_SLUG)) return;

		// Empêche cache & indexation
		nocache_headers();
		header('X-Robots-Tag: noindex, nofollow', true);

		$target = isset($_GET['target']) ? $_GET['target'] : '';
		if (!$target) return $this->safe_home_redirect();

		$decoded = $target;
		if (strpos($decoded, '%') !== false) $decoded = rawurldecode($decoded);
		$decoded = trim($decoded);

		if (!preg_match('#^https://#i', $decoded)) return $this->safe_home_redirect();
		if (!filter_var($decoded, FILTER_VALIDATE_URL)) return $this->safe_home_redirect();

		$current_url = home_url(add_query_arg(null, null));
		if (rtrim($decoded, '/?#') === rtrim($current_url, '/?#')) return $this->safe_home_redirect();

		// ====== Configuration finale (ordre de priorité: options > constantes/filtres > défauts) ======
		$opt = $this->get_options();
		$trackerUrl = trailingslashit( defined('CAMPAIGNS_REDIRECTOR_MATOMO_URL') ? CAMPAIGNS_REDIRECTOR_MATOMO_URL : apply_filters('campaigns_redirector_matomo_url', $opt['matomo_url']) );
		$siteId     = defined('CAMPAIGNS_REDIRECTOR_MATOMO_SITE_ID') ? CAMPAIGNS_REDIRECTOR_MATOMO_SITE_ID : apply_filters('campaigns_redirector_matomo_site_id', $opt['site_id']);
		$mode       = defined('CAMPAIGNS_REDIRECTOR_MODE') ? CAMPAIGNS_REDIRECTOR_MODE : apply_filters('campaigns_redirector_mode', $opt['mode']);

		$logo_url = defined('CAMPAIGNS_REDIRECTOR_LOGO_URL') ? CAMPAIGNS_REDIRECTOR_LOGO_URL : apply_filters('campaigns_redirector_logo_url', $opt['logo_url']);
		if (!$logo_url && function_exists('get_theme_mod')) {
			$custom_logo_id = get_theme_mod('custom_logo');
			if ($custom_logo_id) {
				$img = wp_get_attachment_image_src($custom_logo_id, 'full');
				if ($img && !empty($img[0])) $logo_url = $img[0];
			}
		}

		$target_attr  = esc_attr($decoded);
		$target_js    = esc_js($decoded);
		$matomo_url   = esc_js($trackerUrl);
		$site_id_js   = esc_js($siteId);
		$action_name  = 'Campaigns redirect';
		$noscript_img = esc_attr($trackerUrl . 'matomo.php?idsite=' . rawurlencode($siteId) . '&rec=1&action_name=' . rawurlencode($action_name) . '&url=' . rawurlencode($current_url));
		$logo_attr    = esc_attr($logo_url);

		if (!headers_sent()) header('Content-Type: text/html; charset=utf-8');

		?>
<!doctype html>
<html lang="fr">
<head>
	<meta charset="utf-8">
	<title>Redirection…</title>
	<meta name="robots" content="noindex,nofollow">
	<meta http-equiv="refresh" content="3;url=<?php echo $target_attr; ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<style>
		:root { --bg: #ffffff; }
		html,body{height:100%;margin:0;background:var(--bg)}
		<?php if ($mode === 'stealth'): ?>
		body{opacity:0;}
		<?php else: ?>
		body{display:flex;align-items:center;justify-content:center}
		.logo-wrap{display:flex;align-items:center;justify-content:center;width:160px;height:160px;border-radius:28px;box-shadow:0 8px 30px rgba(0,0,0,.06)}
		.logo-wrap img{max-width:120px;max-height:120px;display:block}
		@keyframes pulse { 0%{transform:scale(1)} 50%{transform:scale(1.04)} 100%{transform:scale(1)} }
		.anim{animation:pulse 1.2s ease-in-out infinite}
		@media (prefers-reduced-motion: reduce){ .anim{animation:none} }
		<?php endif; ?>
	</style>
</head>
<body>
	<?php if ($mode === 'logo'): ?>
		<div class="logo-wrap">
			<?php if ($logo_attr): ?>
				<img src="<?php echo $logo_attr; ?>" alt="" aria-hidden="true" class="anim" />
			<?php else: ?>
				<div class="anim" style="width:96px;height:96px;border-radius:24px;box-shadow:inset 0 0 0 1px rgba(0,0,0,.08)"></div>
			<?php endif; ?>
		</div>
	<?php endif; ?>

	<script>
		var _paq = window._paq = window._paq || [];
		_paq.push(['setRequestMethod', 'beacon']);
		_paq.push(['enableLinkTracking']);
		_paq.push(['trackPageView']);

		(function() {
			var u = "<?php echo $matomo_url; ?>";
			_paq.push(['setTrackerUrl', u + 'matomo.php']);
			_paq.push(['setSiteId', '<?php echo $site_id_js; ?>']);
			var d=document, g=d.createElement('script'), s=d.getElementsByTagName('script')[0];
			g.async = true; g.src = u + 'matomo.js'; s.parentNode.insertBefore(g,s);
		})();

		_paq.push([function() { setTimeout(function(){ window.location.replace("<?php echo $target_js; ?>"); }, 200); }]);
		setTimeout(function(){ window.location.replace("<?php echo $target_js; ?>"); }, 1200);
	</script>

	<noscript>
		<img src="<?php echo $noscript_img; ?>" alt="" referrerpolicy="no-referrer-when-downgrade" style="border:0;position:absolute;left:-9999px;width:1px;height:1px;">
		<meta http-equiv="refresh" content="0;url=<?php echo $target_attr; ?>">
	</noscript>
</body>
</html>
<?php
		exit;
	}

	private function safe_home_redirect() {
		nocache_headers();
		header('X-Robots-Tag: noindex, nofollow', true);
		wp_safe_redirect(home_url('/'), 302);
		exit;
	}
}
Campaigns_Redirector_PageOnly::instance();
