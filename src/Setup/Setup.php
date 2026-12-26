<?php
/**
 * The first screen of a fresh install (DECISIONS «La primera pantalla», 13-11): one card, three questions,
 * then the home page in the first language with the bar on it.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Setup;

use ZeroLingua\Admin\Notice;
use ZeroLingua\Admin\PanelLocale;
use ZeroLingua\AI\AiSettings;
use ZeroLingua\Brand;
use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Core\SiteOptions;
use ZeroLingua\Core\WpmlCompat;
use ZeroLingua\Lang\Catalog;
use ZeroLingua\Lang\Registry;
use ZeroLingua\License\License;
use ZeroLingua\Routing\HomeUrl;

final class Setup {

	/** The admin-post action and its nonce action. */
	public const ACTION = 'zero_lingua_setup';

	/** The plugin's wp-admin page, which is the card while it is owed. */
	public const PAGE = 'zero-lingua';

	/** The commands that need the engine, answered while it sleeps. */
	private const VERBS = array( 'export', 'import', 'lang-meta', 'language', 'pack', 'recollect', 'search-replace', 'set-aside', 'status', 'text', 'translate', 'wpml' );

	public function __construct(
		private readonly Registry $registry,
		private readonly AiSettings $ai,
		private readonly License $license
	) {}

	/** The row, read off the autoloaded set: a site without it (every site that upgraded) pays no query. */
	public static function state(): string {
		return (string) ( wp_load_alloptions()[ Persisted::SETUP ] ?? '' );
	}

	/** The card is owed: nobody answered it, and neither the filter nor a WPML import closed it. */
	public static function pending(): bool {
		if ( ! in_array( self::state(), array( 'pending', 'redirect' ), true ) ) {
			return false;
		}
		// …nor is it ever owed on a site with languages of ours (a restored or migrated one): closed, not slept.
		if ( (bool) Hooks::filter( 'zero_lingua/setup_done', false ) || is_array( get_option( Persisted::WPML_IMPORT ) ) || self::hasData() ) {
			self::finish( '' );
			return false;
		}
		return true;
	}

	/** The engine sleeps (Core\Plugin's early return): the card owed, and no WPML to import, whose sleep keeps its watchers. */
	public static function asleep(): bool {
		return self::pending() && ! WpmlCompat::wpmlActive() && ! WpmlCompat::importer();
	}

	/** Activator, on a fresh install: the card is owed, and after an activation on the Plugins screen, one trip to it. */
	public static function arm( bool $redirect = false ): void {
		if ( ! self::hasData( true ) ) {
			update_option( Persisted::SETUP, $redirect ? 'redirect' : 'pending', true );
		}
	}

	/**
	 * Whether the site already holds languages or texts of ours, whatever DB_VERSION says (a partial restore,
	 * a migration that dropped options, a stale cache): such a site is never put to sleep. $texts also asks
	 * the strings table (one row): at activation and at a schema install over no stamp; the boot asks the registry alone.
	 */
	public static function hasData( bool $texts = false ): bool {
		return count( ( new Registry() )->all() ) > 1 || ( $texts && ( new \ZeroLingua\Store\TranslationMemory() )->sources()->hasSources() );
	}

	private static function finish( string $state ): void {
		$woke = 'pending' !== $state && in_array( self::state(), array( 'pending', 'redirect' ), true );
		'' === $state ? delete_option( Persisted::SETUP ) : update_option( Persisted::SETUP, $state, true );
		if ( $woke ) { // what the activation left owed while nothing listened (Activator), for the first awake cron
			false === get_option( Persisted::SHOWN_SWEEP ) || \ZeroLingua\Admin\LoopShown::arm();
			\ZeroLingua\Detect\RoleSwap::rearm();
			! \ZeroLingua\PrintedSweep\PrintedSweep::active( new Registry() ) || \ZeroLingua\PrintedSweep\PrintedSweep::arm( true );
		}
	}

	/** While the card is owed. */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( self::class, 'redirect' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'answer' ) );
		add_action( 'wp_ajax_' . self::ACTION . '_license', array( $this, 'ajaxLicense' ) );
		add_action( 'wp_ajax_' . self::ACTION . '_mcp_remote', array( $this, 'ajaxMcpRemote' ) );
		if ( defined( 'ZERO_LINGUA_FILE' ) ) {
			add_filter(
				'plugin_action_links_' . plugin_basename( ZERO_LINGUA_FILE ),
				static fn( $links ): array => array_merge(
					array( '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Start setup', 'zero-lingua' ) . '</a>' ),
					(array) $links
				)
			);
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'zero-lingua setup', array( $this, 'cli' ) );
		}
	}

	/**
	 * Asleep only (Core\Plugin's early return): the engine's commands, never registered then, say what is
	 * missing instead of «not a registered subcommand». Where they register (WPML or its tables) none of this.
	 */
	public static function refuseCli(): void {
		foreach ( self::VERBS as $verb ) {
			\WP_CLI::add_command( "zero-lingua {$verb}", static fn() => \WP_CLI::error( 'Zerø Lingua waits for its first setup: run `wp --user=<id> zero-lingua setup --source=<code> --targets=<codes>` first (without --targets it skips it).' ) );
		}
		\ZeroLingua\Cli\SearchReplaceCommand::follow();
	}

	/** Once, on the first wp-admin page after the activation that armed it. */
	public static function redirect(): void {
		if ( 'redirect' !== self::state() || wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		self::finish( 'pending' );
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only
		if ( self::PAGE !== $page ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
			exit;
		}
	}

	public function menu(): void {
		$hook = add_menu_page( 'Zerø Lingua', 'Zerø Lingua', 'manage_options', self::PAGE, array( $this, 'render' ), Brand::dataUri(), 76 );
		add_action(
			"admin_print_styles-{$hook}",
			static function (): void {
				wp_enqueue_style( 'zl-mig', ZERO_LINGUA_URL . 'assets/wpml-migration.css', array(), ZERO_LINGUA_VERSION );
				wp_enqueue_style( 'zl-setup', ZERO_LINGUA_URL . 'assets/setup.css', array( 'zl-mig' ), ZERO_LINGUA_VERSION );
				wp_add_inline_style( 'zl-setup', '.zlsetup__mcp-more{margin-block:10px 0}.zlsetup__mcp-more summary{cursor:pointer;font-size:13px;font-weight:500;color:var(--ink);user-select:none}.zlsetup__mcp-more summary:hover{color:var(--clay)}' );
				wp_register_script( 'zl-setup-card', false, array(), ZERO_LINGUA_VERSION, true );
				wp_add_inline_script( 'zl-setup-card', '(function(){var f=document.querySelector(".zlsetup");if(!f)return;var norm=function(s){return(s||"").toLowerCase().normalize("NFD").replace(/[\u0300-\u036f]/g,"");};var src=f.querySelector("select[name=source]"),find=f.querySelector(".zlsetup__find"),res=f.querySelector(".zlsetup__results"),sub=f.querySelector(".zlsetup__submit"),need=f.querySelector("[data-zl-need]"),chips=[].slice.call(f.querySelectorAll(".zlsetup__chip input")),idx=-1;var syncGo=function(){var ok=chips.some(function(i){return i.checked&&!i.parentNode.hidden;});if(sub){sub.disabled=!ok;}if(need){need.hidden=ok;}};var syncChips=function(){var sv=src?src.value:"";chips.forEach(function(i){if(i.value===sv){i.checked=false;}i.parentNode.hidden=i.value===sv||(!!i.dataset.extra&&!i.checked);});syncGo();};var opts=function(){return res?[].slice.call(res.querySelectorAll(".zlsetup__opt")):[];};var mark=function(n){var list=opts();if(!list.length){idx=-1;if(find)find.removeAttribute("aria-activedescendant");return;}idx=(n%list.length+list.length)%list.length;list.forEach(function(b,k){var on=k===idx;b.classList.toggle("is-active",on);b.setAttribute("aria-selected",on?"true":"false");if(on){if(find)find.setAttribute("aria-activedescendant",b.id);b.scrollIntoView({block:"nearest"});}});};var close=function(){if(!res)return;res.hidden=true;res.innerHTML="";idx=-1;if(find){find.setAttribute("aria-expanded","false");find.removeAttribute("aria-activedescendant");}};var paint=function(){if(!find||!res)return;var q=norm(find.value.trim()),sv=src?src.value:"";if(!q){close();return;}var hits=chips.filter(function(i){if(i.value===sv||i.checked)return false;var hay=norm((i.dataset.native||"")+" "+(i.dataset.en||"")+" "+i.value);return hay.indexOf(q)!==-1;}).slice(0,8);res.innerHTML="";if(!hits.length){var em=document.createElement("span");em.className="zlsetup__empty";em.textContent=res.dataset.empty||"";res.appendChild(em);idx=-1;}else{hits.forEach(function(i){var b=document.createElement("button");b.type="button";b.id="zlsetup-opt-"+i.value;b.role="option";b.className="zlsetup__opt";b.dataset.code=i.value;var st=document.createElement("strong");st.textContent=i.dataset.native||i.value;var sp=document.createElement("span");sp.textContent=(i.dataset.en&&i.dataset.en!==i.dataset.native?i.dataset.en+" · ":"")+i.value;b.appendChild(st);b.appendChild(sp);res.appendChild(b);});}res.hidden=false;find.setAttribute("aria-expanded","true");mark(0);};var pick=function(code){var i=chips.find(function(c){return c.value===code;});if(!i)return;i.checked=true;i.parentNode.hidden=false;if(find)find.value="";close();syncGo();};syncGo();f.addEventListener("change",function(e){var t=e.target;if(!t||!t.name)return;if(t.name==="source"){syncChips();paint();}else if(t.name==="targets[]"){if(t.dataset.extra&&!t.checked){t.parentNode.hidden=true;}syncGo();}else if(t.name==="provider"){var w=t.value==="wp",k=f.querySelector(".zlsetup__key-wrap"),n=f.querySelector(".zlsetup__wpai"),ki=f.querySelector("input[name=key]");if(k){k.hidden=w;}if(n){n.hidden=!w;}if(ki){ki.placeholder=t.value==="gemini"?"AIza...":(t.value==="deepl"?"xxxxxxxx-xxxx-...:fx":(t.value==="openai"?"sk-...":"sk-ant-..."));}}else if(t.name==="ai"){if(sub){sub.textContent=t.value==="mcp"?sub.dataset.labelMcp:(t.value==="yes"?sub.dataset.labelAi:sub.dataset.labelHome);}}});if(find&&res){find.addEventListener("input",paint);find.addEventListener("keydown",function(e){var list=opts();if(e.key==="ArrowDown"){if(!list.length)return;e.preventDefault();mark(idx+1);}else if(e.key==="ArrowUp"){if(!list.length)return;e.preventDefault();mark(idx-1);}else if(e.key==="Enter"){var cur=list[idx>=0?idx:0];if(cur){e.preventDefault();pick(cur.dataset.code);}}else if(e.key==="Escape"){if(!res.hidden){e.preventDefault();close();}}});res.addEventListener("pointermove",function(e){var b=e.target.closest(".zlsetup__opt"),list=opts(),k=b?list.indexOf(b):-1;if(k>=0&&k!==idx){mark(k);}});res.addEventListener("click",function(e){var b=e.target.closest(".zlsetup__opt");if(b){pick(b.dataset.code);}});document.addEventListener("click",function(e){if(!e.target.closest(".zlsetup__search")){close();}});}var panel=f.querySelector(".zlsetup__panel");if(panel){var unlock=function(){f.querySelectorAll(".zlsetup__gate").forEach(function(g){g.hidden=true;});var ks=f.querySelector(".zlsetup__keys"),mc=f.querySelector(".zlsetup__mcp");if(ks)ks.hidden=false;if(mc)mc.hidden=false;f.querySelectorAll("[data-pro-tag]").forEach(function(tg){tg.classList.add("is-on");tg.textContent="✓ "+(panel.dataset.proLabel||"Pro");});};f.querySelectorAll(".zlsetup__gate").forEach(function(g){var lic=g.querySelector(".zlsetup__lic"),btn=g.querySelector(".zlsetup__pro-btn"),msg=g.querySelector(".zlsetup__pro-msg"),btnTxt=btn?btn.textContent:"";var act=function(){if(!lic||!btn||btn.disabled)return;var val=lic.value.trim();if(!val){lic.focus();return;}btn.disabled=true;btn.textContent=panel.dataset.checking||"Checking…";if(msg){msg.hidden=true;msg.textContent="";}var fd=new FormData();fd.append("action","zero_lingua_setup_license");fd.append("_wpnonce",panel.dataset.nonce||"");fd.append("key",val);fetch(panel.dataset.ajax,{method:"POST",credentials:"same-origin",body:fd}).then(function(r){return r.json();}).then(function(d){if(d&&d.success){unlock();}else{btn.disabled=false;btn.textContent=btnTxt;if(msg){msg.textContent=(d&&d.data&&d.data.message)||panel.dataset.err||"";msg.hidden=false;}}}).catch(function(){btn.disabled=false;btn.textContent=btnTxt;if(msg){msg.textContent=panel.dataset.err||"";msg.hidden=false;}});};if(btn){btn.addEventListener("click",act);}if(lic){lic.addEventListener("keydown",function(e){if(e.key==="Enter"){e.preventDefault();act();}});}});}var mcp=f.querySelector(".zlsetup__mcp");if(mcp){var remSw=mcp.querySelector("input[name=mcp_remote]");var saveRemote=function(on){if(!panel||!panel.dataset.ajax)return Promise.resolve(false);var fd=new FormData();fd.append("action","zero_lingua_setup_mcp_remote");fd.append("_wpnonce",panel.dataset.nonce||"");fd.append("enabled",on?"1":"0");return fetch(panel.dataset.ajax,{method:"POST",credentials:"same-origin",body:fd}).then(function(r){return r.json();}).then(function(d){var ok=!!(d&&d.success);if(remSw&&!ok){remSw.checked=!on;}return ok;}).catch(function(){if(remSw){remSw.checked=!on;}return false;});};var deepUrl=function(c){var ep=mcp.dataset.endpoint||"",sn=(mcp.dataset.siteName||"").trim().slice(0,28),nm=sn?"Zerø Lingua ("+sn+")":"Zerø Lingua";if(!ep)return"";if(c==="claude")return"https://claude.ai/customize/connectors?modal=add-custom-connector&connectorName="+encodeURIComponent(nm)+"&connectorUrl="+encodeURIComponent(ep);if(c==="cursor")return"cursor://anysphere.cursor-deeplink/mcp/install?name=zero-lingua&config="+encodeURIComponent(btoa(JSON.stringify({type:"http",url:ep})));if(c==="vscode")return"vscode:mcp/install?"+encodeURIComponent(JSON.stringify({name:"zero-lingua",type:"http",url:ep}));return"";};if(remSw){remSw.addEventListener("change",function(){saveRemote(remSw.checked);});}var copyText=function(txt,btn){var done=function(ok){if(!btn)return;if(!btn.dataset.origLabel){btn.dataset.origLabel=btn.textContent;}btn.textContent=ok?mcp.dataset.copied:mcp.dataset.copyError;setTimeout(function(){btn.textContent=btn.dataset.origLabel||mcp.dataset.copyLabel||"Copy";},1400);};var manual=function(){var field=document.createElement("textarea");field.readOnly=true;field.value=txt;field.className="zlsetup__code";btn.after(field);field.select();field.onblur=function(){field.remove();};done(false);};if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(txt).then(function(){done(true);},manual);}else{manual();}};mcp.addEventListener("click",function(e){var sw=e.target.closest("[data-mcp-switch]");if(sw){var k=sw.dataset.mcpSwitch;mcp.querySelectorAll("[data-mcp-pane]").forEach(function(p){p.hidden=p.dataset.mcpPane!==k;});return;}var ob=e.target.closest("button[data-mcp-open]");if(ob){var url=deepUrl(ob.dataset.mcpOpen||"");if(!url)return;var web=url.indexOf("https://")===0;var go=function(w){if(w){w.location.href=url;}else if(web){window.open(url,"_blank","noopener");}else{window.location.href=url;}};if(remSw&&!remSw.checked){var w=web?window.open("about:blank","_blank"):null;if(w){try{w.opener=null;}catch(err){}}remSw.checked=true;ob.disabled=true;saveRemote(true).then(function(ok){ob.disabled=false;if(ok){go(w);}else if(w){try{w.close();}catch(err){}}});}else{go(null);}return;}var cp=e.target.closest("button[data-copy]");if(cp){copyText(cp.dataset.copy||"",cp);return;}var pwBtn=e.target.closest(".zlsetup__pw-btn");if(pwBtn&&!pwBtn.disabled){var orig=pwBtn.textContent,note=mcp.querySelector(".zlsetup__pw-note"),cell=mcp.querySelector(".zlsetup__pw-cell"),acts=mcp.querySelector(".zlsetup__mcp-actions");pwBtn.disabled=true;pwBtn.textContent=mcp.dataset.creating||"Creating…";if(note){note.hidden=true;note.textContent="";note.classList.remove("is-err");}fetch((mcp.dataset.rest||"")+"users/me/application-passwords",{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json","X-WP-Nonce":mcp.dataset.restNonce||""},body:JSON.stringify({name:"Zerø Lingua MCP"})}).then(function(r){return r.json().then(function(d){return{ok:r.ok,d:d};});}).then(function(res){if(!res.ok||!res.d||!res.d.password){throw new Error((res.d&&res.d.message)||mcp.dataset.pwErr||"");}var pw=res.d.password,site=mcp.dataset.site||"",usr=mcp.dataset.user||"";if(cell){cell.innerHTML="";var code=document.createElement("code");code.className="zlsetup__pw";code.textContent=pw;var cb=document.createElement("button");cb.type="button";cb.className="zlsetup__mini-btn";cb.dataset.copy=pw;cb.textContent=mcp.dataset.copyLabel||"Copy";cell.appendChild(code);cell.appendChild(cb);}if(acts){var pBtn=acts.querySelector("[data-copy-kind=prompt]"),jBtn=acts.querySelector("[data-copy-kind=json]");if(pBtn){pBtn.dataset.copy="Add the Zerø Lingua MCP server to my MCP config without removing my existing servers:\n\nServer name: zero-lingua\nCommand: npx -y @zerolingua/mcp\nEnvironment variables:\n- ZL_SITE_URL="+site+"\n- ZL_USER="+usr+"\n- ZL_APP_PASSWORD="+pw;}if(jBtn){jBtn.dataset.copy=JSON.stringify({mcpServers:{"zero-lingua":{command:"npx",args:["-y","@zerolingua/mcp"],env:{ZL_SITE_URL:site,ZL_USER:usr,ZL_APP_PASSWORD:pw}}}},null,2);}acts.hidden=false;}if(note){note.textContent=mcp.dataset.pwNote||"";note.hidden=false;}}).catch(function(err){pwBtn.disabled=false;pwBtn.textContent=orig;if(note){note.textContent=(err&&err.message)||mcp.dataset.pwErr||"";note.classList.add("is-err");note.hidden=false;}});}});}})();' );
				wp_enqueue_script( 'zl-setup-card' );
			}
		);
	}

	/** Setup reminder across wp-admin (except the card itself and plugin updater screens); under WPML its own notice leads. */
	public function notice(): void {
		$pagenow = is_string( $GLOBALS['pagenow'] ?? null ) ? $GLOBALS['pagenow'] : '';
		$page    = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only
		if ( ! current_user_can( 'manage_options' ) || WpmlCompat::wpmlActive() || self::PAGE === $page || in_array( $pagenow, array( 'update.php', 'update-core.php' ), true ) ) {
			return;
		}
		echo Notice::html( 'notice-info', esc_html__( 'Choose your languages to start translating.', 'zero-lingua' ), Notice::button( admin_url( 'admin.php?page=' . self::PAGE ), __( 'Start setup', 'zero-lingua' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in html()
	}

	public function render(): void {
		$kept = get_transient( self::ACTION . get_current_user_id() );
		delete_transient( self::ACTION . get_current_user_id() );
		// The page's own heading first: WordPress puts every notice after the first heading in `.wrap`.
		echo '<div class="wrap zlmig-scope"><h1>Zerø Lingua <span class="zlmig-version">v' . esc_html( ZERO_LINGUA_VERSION ) . '</span></h1>';
		Card::render( $this->registry, is_array( $kept ) ? $kept : array(), WpmlCompat::importer() && ! isset( $_GET['fresh'] ), $this->license->knownUnlocked() ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: «Start without importing»
		echo '</div>';
	}

	/** The card's one submit: «Skip for now», or the three answers. A refusal keeps them for the card. */
	public function answer(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot do that.', 'zero-lingua' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		$in   = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field is sanitized where it is used
		$page = admin_url( 'admin.php?page=' . self::PAGE );
		if ( 'skip' === ( $in['do'] ?? '' ) ) {
			self::finish( '' );
			wp_safe_redirect( WpmlCompat::wpmlActive() ? $page : HomeUrl::root() . '?zero-lingua&zl_settings=languages' );
			exit;
		}
		$ai_choice = (string) ( $in['ai'] ?? 'no' );
		$ai_kept   = 'yes' === $ai_choice ? true : ( 'mcp' === $ai_choice ? 'mcp' : false );
		$kept      = array( 'source' => (string) ( $in['source'] ?? '' ), 'targets' => array_map( 'strval', (array) ( $in['targets'] ?? array() ) ), 'ai' => $ai_kept, 'provider' => sanitize_key( (string) ( $in['provider'] ?? '' ) ) );
		$mcp_lic   = trim( (string) ( $in['mcp_license'] ?? '' ) );
		$ai_in     = 'yes' === $ai_choice
			? array( 'provider' => $kept['provider'], 'key' => trim( (string) ( $in['key'] ?? '' ) ), 'license' => sanitize_text_field( (string) ( $in['license'] ?? '' ) ) )
			: ( 'mcp' === $ai_choice ? array( 'mode' => 'mcp', 'license' => sanitize_text_field( '' !== $mcp_lic ? $mcp_lic : (string) ( $in['license'] ?? '' ) ), 'mcp_remote' => ! empty( $in['mcp_remote'] ) ? '1' : '0' ) : null );
		$out       = $this->confirm( $kept['source'], $kept['targets'], $ai_in );
		if ( isset( $out['refused'] ) ) {
			set_transient( self::ACTION . get_current_user_id(), $kept + array( 'refused' => $out['refused'] ), MINUTE_IN_SECONDS );
		}
		wp_safe_redirect( isset( $out['refused'] ) || WpmlCompat::wpmlActive() ? $page : ( $out['url'] ?? $page ) );
		exit;
	}

	/**
	 * The three answers, written and nothing more (L26768): one registry write, the key, the license.
	 *
	 * @param list<string>              $targets
	 * @param array<string,string>|null $ai provider, key, license — null for «by hand»
	 * @return array{url?:string,refused?:string}
	 */
	public function confirm( string $source, array $targets, ?array $ai = null ): array {
		$source  = Registry::sanitizeCode( $source );
		$entry   = Catalog::entry( $source );
		$targets = array_values( array_unique( array_filter( array_map( array( Registry::class, 'sanitizeCode' ), $targets ), static fn( string $c ): bool => $c !== $source && null !== Catalog::entry( $c ) ) ) );
		if ( null === $entry || '' === $source ) {
			return array( 'refused' => __( 'Unknown language.', 'zero-lingua' ) );
		}
		if ( array() === $targets ) {
			return array( 'refused' => __( 'Pick at least one language to translate into.', 'zero-lingua' ) );
		}
		$mode   = '';
		$is_mcp = null !== $ai && 'mcp' === ( $ai['mode'] ?? '' );
		if ( null !== $ai ) {
			if ( '' !== ( $ai['license'] ?? '' ) ) {
				$this->activateLicense( $ai['license'] );
			}
			if ( $is_mcp && '1' === ( $ai['mcp_remote'] ?? '' ) && $this->license->unlocked() ) {
				SiteOptions::save( array( 'mcp_remote' => true ) );
			}
			if ( ! $is_mcp ) {
				if ( 'wp' === ( $ai['provider'] ?? '' ) ) {
					$this->ai->save( array( 'provider' => 'wp', 'model' => '' ) );
				} elseif ( '' !== ( $ai['key'] ?? '' ) ) {
					$this->ai->save( array( 'provider' => $ai['provider'], 'keys' => array( $ai['provider'] => $ai['key'] ) ) );
				}
				$mode = $this->ai->hasKey() && $this->license->unlocked() ? ':ai' : ':lic';
			}
		}
		// WordPress' own locale when it already is this language (its region kept), else the catalog's.
		$wplang = get_option( 'WPLANG', '' );
		$wp     = is_string( $wplang ) && '' !== $wplang ? $wplang : 'en_US';
		$locale = ( Catalog::forLocale( $wp )['code'] ?? '' ) === $source ? $wp : (string) $entry['locale'];
		// The hook fires for everybody; only our rebuild of every term waits, owed to the sweep (L26768).
		\ZeroLingua\Routing\TermRoutesCollector::$owed = true;
		try {
			$this->registry->update(
				static function ( array $langs ) use ( $source, $entry, $locale, $targets ): array {
					foreach ( $langs as &$lang ) {
						if ( ! empty( $lang['default'] ) && ( $lang['code'] ?? '' ) !== $source ) {
							$lang = array_merge( $lang, $entry, array( 'locale' => $locale, 'prefix' => $source, 'hreflang' => '' ) );
						}
					}
					unset( $lang );
					// No language row at all (an emptied `zl_languages`, M7): the source comes first.
					if ( array() === array_filter( array_column( $langs, 'default' ) ) ) {
						$langs = array_values( array_filter( $langs, static fn( array $l ): bool => ( $l['code'] ?? '' ) !== $source ) );
						array_unshift( $langs, array_merge( $entry, array( 'locale' => $locale, 'prefix' => $source, 'hreflang' => '', 'enabled' => true, 'default' => true, 'order' => 0 ) ) );
					}
					foreach ( array_diff( $targets, array_column( $langs, 'code' ) ) as $code ) {
						$langs[] = array_merge( (array) Catalog::entry( $code ), array( 'prefix' => $code, 'enabled' => true, 'default' => false, 'order' => count( $langs ) ) );
					}
					return $langs;
				}
			);
		} finally {
			\ZeroLingua\Routing\TermRoutesCollector::$owed = false;
		}
		update_option( 'zl_term_routes_v1', 0, true ); // Migration::TABLE's term routes, owed again with the targets in
		update_option( Persisted::FRESH_VER, ZERO_LINGUA_VERSION, true ); // Suppress "What is new" on a brand-new install
		// Keep the acting admin's wp-admin language intact if their profile was on Site Default.
		if ( $locale !== $wp && function_exists( 'get_current_user_id' ) && function_exists( 'get_user_meta' ) && function_exists( 'update_user_meta' ) ) {
			$uid         = (int) get_current_user_id();
			$user_locale = $uid > 0 ? get_user_meta( $uid, 'locale', true ) : null;
			if ( $uid > 0 && '' === ( is_scalar( $user_locale ) ? (string) $user_locale : '' ) ) {
				update_user_meta( $uid, 'locale', $wp );
			}
		}
		Packs::owe( $locale === $wp ? '' : $locale, get_current_user_id(), array_map( static fn( string $c ): string => (string) ( Catalog::entry( $c )['locale'] ?? '' ), $targets ) );
		if ( $is_mcp ) {
			self::finish( '' );
			return array( 'url' => HomeUrl::root() . '?zero-lingua' );
		}
		self::finish( $targets[0] . $mode );
		return array( 'url' => HomeUrl::root() . $targets[0] . '/#zl-es=' . rawurlencode( $targets[0] ) );
	}

	/**
	 * Activate a pasted license key with a 5-second timeout so a slow server never stalls setup.
	 *
	 * @return array{success:bool,status?:string,message?:string}
	 */
	private function activateLicense( string $key ): array {
		$short = fn( $args, $url = '' ) => is_array( $args ) && is_string( $url ) && $this->license->ownsEndpoint( $url ) ? array( 'timeout' => 5 ) + $args : $args;
		add_filter( 'http_request_args', $short, 10, 2 );
		try {
			return $this->license->activate( $key );
		} finally {
			remove_filter( 'http_request_args', $short, 10 );
		}
	}

	/** Verify and activate a Pro license key live from the setup card. */
	public function ajaxLicense(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot do that.', 'zero-lingua' ) ), 403 );
		}
		check_ajax_referer( self::ACTION . '_license' );
		$key = sanitize_text_field( (string) wp_unslash( $_POST['key'] ?? '' ) );
		if ( '' === $key ) {
			wp_send_json_error( array( 'message' => __( 'Enter a license key.', 'zero-lingua' ) ) );
		}
		$res = $this->activateLicense( $key );
		if ( ! empty( $res['success'] ) || $this->license->unlocked() ) {
			wp_send_json_success( array( 'message' => __( 'Pro active', 'zero-lingua' ) ) );
		}
		wp_send_json_error( array( 'message' => (string) ( $res['message'] ?? __( 'Could not activate that license key.', 'zero-lingua' ) ) ) );
	}

	/** Toggle the remote MCP endpoint live from the setup card (opt-in, Pro only). */
	public function ajaxMcpRemote(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot do that.', 'zero-lingua' ) ), 403 );
		}
		check_ajax_referer( self::ACTION . '_license' );
		if ( ! $this->license->unlocked() ) {
			wp_send_json_error( array( 'message' => __( 'Activate a Pro license first.', 'zero-lingua' ) ), 403 );
		}
		$on = '1' === sanitize_text_field( (string) wp_unslash( $_POST['enabled'] ?? '' ) );
		SiteOptions::save( array( 'mcp_remote' => $on ) );
		wp_send_json_success( array( 'enabled' => SiteOptions::mcpRemote() ) );
	}

	/**
	 * Close the first-run setup without its screen.
	 *
	 * ## OPTIONS
	 *
	 * [--source=<code>]
	 * : The language the content is written in. Default: the one the site proposed.
	 *
	 * [--targets=<codes>]
	 * : Languages to translate into, comma-separated; hidden from visitors until shown. None: the setup is skipped.
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=1 zero-lingua setup --source=pl --targets=en,de
	 *
	 * @param list<string>         $args
	 * @param array<string,string> $assoc
	 */
	public function cli( array $args, array $assoc ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			\WP_CLI::error( 'This needs an administrator: run it as wp --user=<id|login|email> zero-lingua setup …' );
		}
		$targets = array_filter( explode( ',', (string) ( $assoc['targets'] ?? '' ) ) );
		$unknown = array_filter( array_merge( $targets, array( (string) ( $assoc['source'] ?? 'en' ) ) ), static fn( string $c ): bool => null === Catalog::entry( Registry::sanitizeCode( $c ) ) );
		if ( array() !== $unknown ) {
			\WP_CLI::error( 'Unknown language code: ' . implode( ', ', $unknown ) );
		}
		if ( array() === $targets ) {
			if ( isset( $assoc['source'] ) ) {
				\WP_CLI::error( '--source needs --targets. To skip the setup with the proposed source, give neither.' );
			}
			self::finish( '' );
			\WP_CLI::success( 'Setup skipped: the site starts with its source language alone.' );
			return;
		}
		$def_code = $this->registry->default()['code'] ?? '';
		$out      = $this->confirm( $assoc['source'] ?? ( is_string( $def_code ) ? $def_code : '' ), $targets );
		if ( isset( $out['refused'] ) ) {
			\WP_CLI::error( $out['refused'] );
		}
		Packs::run(); // a console may wait for WordPress' packs; a person's request never does
		\WP_CLI::success( 'Set up. The languages stay hidden from visitors until shown; the first one: ' . ( $out['url'] ?? '' ) );
	}

	private static bool $welcoming = false;

	/** Whether this request carries the one-time setup welcome on the home page. */
	public static function isWelcoming(): bool {
		return self::$welcoming;
	}

	/**
	 * `wp` 20, for an administrator, once the card is answered: the ONE welcome, on the home page in the card's
	 * first language, with the page's texts collected now so the bar finds them. Spent by the welcome itself
	 * when it shows (seen()): a page without the bar (toolbar off, no `#zl-es=`) spends nothing.
	 *
	 * @param (\Closure():?\ZeroLingua\Core\Recollector)|null $ensure_recollector wires Recollector on demand once
	 */
	public static function welcome( ?\Closure $ensure_recollector = null ): void {
		self::$welcoming = false;
		[ $lang, $mode, $collected ] = array_pad( explode( ':', self::state() ), 3, '' );
		if ( '' === $lang || ! is_admin_bar_showing() || ! is_front_page() || ! function_exists( 'zero_lingua_current_language' ) || zero_lingua_current_language() !== $lang ) {
			return; // no toolbar, no bar: nothing to welcome, nothing to collect
		}
		if ( '' === $collected ) { // once: the third part of the row says it was done
			$recollector = \ZeroLingua\Core\Plugin::recollector() ?? ( null !== $ensure_recollector ? $ensure_recollector() : null );
			if ( null !== $recollector ) {
				$posts = is_singular() ? array( get_queried_object() ) : (array) $GLOBALS['wp_query']->posts;
				$parts = get_posts(
					array(
						'post_type'      => array( 'wp_template', 'wp_template_part', 'wp_block', 'wp_navigation' ),
						'post_status'    => 'publish',
						'posts_per_page' => 50,
						'no_found_rows'  => true,
					)
				);
				foreach ( array_merge( $posts, $parts ) as $post ) {
					if ( $post instanceof \WP_Post ) {
						$recollector->collectPost( $post );
					}
				}
				// The menu names other pages: what the armed pass gets through in an admin page's budget, so the count holds.
				$recollector->runBatch( \ZeroLingua\Core\CronFallback::BUDGET );
				self::finish( $lang . ':' . $mode . ':c' );
			}
		}
		self::$welcoming = true;
		$name = (string) ( Catalog::entry( $lang )['native_name'] ?? $lang );
		add_action(
			'wp_enqueue_scripts',
			static function () use ( $lang, $mode, $name ): void {
				if ( ! wp_script_is( 'zl-panel', 'enqueued' ) ) {
					return;
				}
				wp_enqueue_style( 'zl-setup', ZERO_LINGUA_URL . 'assets/setup.css', array( 'zl-panel' ), ZERO_LINGUA_VERSION );
				wp_enqueue_script( 'zl-setup-welcome', ZERO_LINGUA_URL . 'assets/setup-welcome.js', array( 'zl-panel' ), ZERO_LINGUA_VERSION, true );
				$words = PanelLocale::speak(
					static fn(): array => array(
						/* translators: %1$s: a language's name, such as English; %2$s: the bar's own button that shows a language to visitors */
						'ai'   => __( 'Your home page in %1$s, translating with AI. Approve it, then press “%2$s” to show it to visitors.', 'zero-lingua' ),
						/* translators: %1$s: a language's name, such as English; %2$s: the bar's own button that shows a language to visitors */
						'lic'  => __( 'Your home page in %1$s, ready to translate by hand: AI waits for a license (Open console → settings → license & privacy). Click any highlighted text to translate it, then press “%2$s” to show it to visitors.', 'zero-lingua' ),
						/* translators: %1$s: a language's name, such as English; %2$s: the bar's own button that shows a language to visitors */
						'hand' => __( 'Your home page in %1$s, ready to translate. Click any highlighted text to translate it, then press “%2$s” to show it to visitors.', 'zero-lingua' ),
					)
				);
				wp_localize_script(
					'zl-setup-welcome',
					'ZL_SETUP',
					array(
						'lang' => $lang,
						'ai'   => 'ai' === $mode,
						'said' => str_replace( '%1$s', $name, $words[ 'lic' === $mode ? 'lic' : 'hand' ] ),
						'aiSaid' => str_replace( '%1$s', $name, $words['ai'] ),
						'seen' => add_query_arg( array( 'action' => self::ACTION . '_seen', '_wpnonce' => wp_create_nonce( self::ACTION . '_seen' ) ), admin_url( 'admin-ajax.php' ) ),
					)
				);
			},
			101
		);
	}

	/** admin-ajax, from the welcome the moment it shows: spent, whatever the tab does next. */
	public static function seen(): void {
		check_ajax_referer( self::ACTION . '_seen' );
		if ( current_user_can( 'manage_options' ) && ! in_array( self::state(), array( 'pending', 'redirect' ), true ) ) {
			self::finish( '' );
		}
		wp_send_json_success();
	}

	/** `zero_lingua/languages_changed`: the welcome is owed no more once its language is shown, or gone. */
	public static function shown(): void {
		$lang     = strtok( self::state(), ':' );
		$registry = new Registry();
		if ( false !== $lang && ( null === $registry->get( $lang ) || $registry->isLive( $lang ) ) ) {
			self::finish( '' );
		}
	}
}
