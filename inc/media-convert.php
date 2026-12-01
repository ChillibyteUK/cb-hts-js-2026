<?php
/**
 * Tools → Convert Media to WebP: batch-convert existing JPEG/PNG media.
 *
 * Companion to inc/media.php (which only handles NEW uploads). Runs entirely
 * from wp-admin — no WP-CLI or server access needed. The page drives an AJAX
 * loop that converts a few attachments per request; for each one it converts
 * the full-size file, switches the attachment to the .webp, regenerates
 * sub-sizes, rewrites old URLs in posts/postmeta/options/termmeta
 * (serialization-safe), and optionally deletes the original files.
 *
 * Already-converted attachments drop out of the queue, so "delete originals"
 * has to be ticked on the run that converts them. Back up the database and
 * uploads folder first.
 *
 * @package cb-hts-js-2026
 */

defined( 'ABSPATH' ) || exit;

/**
 * Query args for convertible attachments.
 *
 * @param int $after_id Only attachments with an ID above this.
 * @param int $limit    Max rows (-1 for all).
 * @return array
 */
function cb_hts_js_2026_convert_media_ids( $after_id = 0, $limit = -1 ) {
	global $wpdb;

	$limit_sql = $limit > 0 ? $wpdb->prepare( 'LIMIT %d', $limit ) : '';

	return array_map(
		'intval',
		$wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN ('image/jpeg','image/png') AND ID > %d ORDER BY ID ASC {$limit_sql}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $limit_sql is prepared above.
				$after_id
			)
		)
	);
}

/**
 * Recursively string-replace inside scalars, arrays and stdClass objects.
 *
 * @param mixed $data  Data.
 * @param array $pairs Old => new.
 * @param bool  $ok    Set false if something unsafe (other object) was met.
 * @return mixed
 */
function cb_hts_js_2026_convert_media_replace( $data, $pairs, &$ok ) {
	if ( is_string( $data ) ) {
		return strtr( $data, $pairs );
	}
	if ( is_array( $data ) ) {
		foreach ( $data as $k => $v ) {
			$data[ $k ] = cb_hts_js_2026_convert_media_replace( $v, $pairs, $ok );
		}
		return $data;
	}
	if ( is_object( $data ) ) {
		if ( 'stdClass' !== get_class( $data ) ) {
			$ok = false;
			return $data;
		}
		foreach ( get_object_vars( $data ) as $k => $v ) {
			$data->$k = cb_hts_js_2026_convert_media_replace( $v, $pairs, $ok );
		}
	}
	return $data;
}

/**
 * Replace a value (plain or serialized) if it contains any old path.
 *
 * @param string $value Stored value.
 * @param array  $pairs Old => new.
 * @return string|null New value, or null when unchanged / unsafe to touch.
 */
function cb_hts_js_2026_convert_media_replace_value( $value, $pairs ) {
	if ( is_serialized( $value ) ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		$data = @unserialize( $value, array( 'allowed_classes' => array( 'stdClass' ) ) );
		if ( false === $data && 'b:0;' !== $value ) {
			return null;
		}
		$ok  = true;
		$new = cb_hts_js_2026_convert_media_replace( $data, $pairs, $ok );
		if ( ! $ok ) {
			return null;
		}
		$new = serialize( $new ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		return $new !== $value ? $new : null;
	}

	$new = strtr( $value, $pairs );
	return $new !== $value ? $new : null;
}

/**
 * Rewrite old upload paths to new ones across the database.
 *
 * @param array  $pairs Old relative path => new relative path.
 * @param string $stem  Relative path (no extension) used to find candidate rows.
 * @return void
 */
function cb_hts_js_2026_convert_media_rewrite_db( $pairs, $stem ) {
	global $wpdb;

	// Match both plain and JSON-escaped ("\/") slashes, as block attributes
	// and some builders store them.
	$escaped = array();
	foreach ( $pairs as $old => $new ) {
		$escaped[ str_replace( '/', '\\/', $old ) ] = str_replace( '/', '\\/', $new );
	}
	$pairs = $pairs + $escaped;

	$like_a = '%' . $wpdb->esc_like( $stem ) . '%';
	$like_b = '%' . $wpdb->esc_like( str_replace( '/', '\\/', $stem ) ) . '%';

	$targets = array(
		array( $wpdb->posts, 'ID', array( 'post_content', 'post_excerpt', 'post_content_filtered' ), '' ),
		array( $wpdb->postmeta, 'meta_id', array( 'meta_value' ), "AND meta_key NOT IN ('_wp_attached_file','_wp_attachment_metadata')" ),
		array( $wpdb->options, 'option_id', array( 'option_value' ), '' ),
		array( $wpdb->termmeta, 'meta_id', array( 'meta_value' ), '' ),
	);

	foreach ( $targets as $target ) {
		list( $table, $pk, $columns, $extra ) = $target;
		foreach ( $columns as $col ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table/column names are fixed above.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$pk} AS pk, {$col} AS val FROM {$table} WHERE ({$col} LIKE %s OR {$col} LIKE %s) {$extra}", $like_a, $like_b ) );
			foreach ( $rows as $row ) {
				$new = cb_hts_js_2026_convert_media_replace_value( $row->val, $pairs );
				if ( null !== $new ) {
					$wpdb->update( $table, array( $col => $new ), array( $pk => $row->pk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
			}
		}
	}
}

/**
 * Path relative to the uploads base dir.
 *
 * @param string $abs Absolute path.
 * @return string
 */
function cb_hts_js_2026_convert_media_rel( $abs ) {
	$base = trailingslashit( wp_get_upload_dir()['basedir'] );
	return ltrim( substr( $abs, strlen( $base ) ), '/' );
}

/**
 * Convert one attachment to WebP.
 *
 * @param int  $id     Attachment ID.
 * @param bool $dry    Report only; change nothing.
 * @param bool $delete Delete the original files afterwards.
 * @return array { status: converted|skipped, message: string, saved: int }
 */
function cb_hts_js_2026_convert_media_attachment( $id, $dry, $delete ) {
	$skip = static function ( $message ) {
		return array(
			'status'  => 'skipped',
			'message' => $message,
			'saved'   => 0,
		);
	};

	$file = get_attached_file( $id );
	if ( ! $file || ! file_exists( $file ) ) {
		return $skip( 'file missing on disk' );
	}

	$meta = wp_get_attachment_metadata( $id );
	$meta = is_array( $meta ) ? $meta : array();

	// A "-scaled" attachment keeps the untouched upload as original_image;
	// convert from that so the result is capped by us, not by core.
	$dir    = dirname( $file );
	$source = $file;
	if ( ! empty( $meta['original_image'] ) && file_exists( $dir . '/' . $meta['original_image'] ) ) {
		$source = $dir . '/' . $meta['original_image'];
	}

	$dest = $dir . '/' . preg_replace( '/\.(jpe?g|png)$/i', '', basename( $source ) ) . '.webp';
	if ( file_exists( $dest ) ) {
		return $skip( 'a .webp with that name already exists' );
	}

	$old_bytes = filesize( $file );

	if ( $dry ) {
		$tmp = wp_tempnam( 'cbwebp' ) . '.webp';
		$ok  = cb_hts_js_2026_convert_to_webp( $source, $tmp );
		$new = $ok ? filesize( $tmp ) : 0;
		wp_delete_file( $tmp );
		if ( ! $ok ) {
			return $skip( 'WebP would not be smaller than the original' );
		}
		return array(
			'status'  => 'converted',
			'message' => 'would convert',
			'saved'   => max( 0, $old_bytes - $new ),
		);
	}

	if ( ! cb_hts_js_2026_convert_to_webp( $source, $dest ) ) {
		return $skip( 'WebP not smaller than the original, or conversion failed' );
	}

	// Record every old file: relative path (for URL mapping) and the size key.
	$old_files = array( $file, $source );
	$old_map   = array( cb_hts_js_2026_convert_media_rel( $file ) => null );
	if ( $source !== $file ) {
		$old_map[ cb_hts_js_2026_convert_media_rel( $source ) ] = null;
	}
	$rel_dir = trailingslashit( dirname( cb_hts_js_2026_convert_media_rel( $file ) ) );
	foreach ( ( $meta['sizes'] ?? array() ) as $key => $size ) {
		$old_files[]                       = $dir . '/' . $size['file'];
		$old_map[ $rel_dir . $size['file'] ] = $key;
	}

	// Move the attachment over to the new file and regenerate sub-sizes.
	update_attached_file( $id, $dest );
	wp_update_post(
		array(
			'ID'             => $id,
			'post_mime_type' => 'image/webp',
			'guid'           => preg_replace( '/\.(jpe?g|png)$/i', '.webp', get_post_field( 'guid', $id ) ),
		)
	);
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$new_meta = wp_generate_attachment_metadata( $id, $dest );
	wp_update_attachment_metadata( $id, $new_meta );

	$new_rel  = cb_hts_js_2026_convert_media_rel( $dest );
	$new_dir  = trailingslashit( dirname( $new_rel ) );
	$new_size = $new_meta['sizes'] ?? array();

	// Size for size by key; a size the regenerated set lacks falls back to
	// the full-size WebP.
	$pairs = array();
	foreach ( $old_map as $old_rel => $key ) {
		$pairs[ $old_rel ] = ( null !== $key && isset( $new_size[ $key ] ) ) ? $new_dir . $new_size[ $key ]['file'] : $new_rel;
	}

	$stem = preg_replace( '/-scaled$/', '', preg_replace( '/\.[^.\/]+$/', '', cb_hts_js_2026_convert_media_rel( $source ) ) );
	cb_hts_js_2026_convert_media_rewrite_db( $pairs, $stem );

	if ( $delete ) {
		foreach ( array_unique( $old_files ) as $old_file ) {
			if ( $old_file !== $dest && file_exists( $old_file ) ) {
				wp_delete_file( $old_file );
			}
		}
	}

	return array(
		'status'  => 'converted',
		'message' => 'converted',
		'saved'   => max( 0, $old_bytes - filesize( $dest ) ),
	);
}

/**
 * AJAX: convert the next batch of attachments.
 *
 * @return void
 */
function cb_hts_js_2026_convert_media_ajax() {
	check_ajax_referer( 'cb_hts_js_2026_convert_media' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Not allowed.', 403 );
	}
	if ( ! cb_hts_js_2026_webp_supported() ) {
		wp_send_json_error( 'This server cannot write WebP.' );
	}

	// phpcs:disable WordPress.Security.NonceVerification -- verified above.
	$after  = isset( $_POST['after'] ) ? absint( $_POST['after'] ) : 0;
	$dry    = ! empty( $_POST['dry'] ) && '0' !== $_POST['dry'];
	$delete = ! empty( $_POST['delete'] ) && '0' !== $_POST['delete'];
	// phpcs:enable

	// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
	@set_time_limit( 120 );

	$ids     = cb_hts_js_2026_convert_media_ids( $after, 3 );
	$results = array();
	foreach ( $ids as $id ) {
		$result          = cb_hts_js_2026_convert_media_attachment( $id, $dry, $delete );
		$result['id']    = $id;
		$result['title'] = get_the_title( $id );
		$results[]       = $result;
		$after           = $id;
	}

	if ( ! $dry ) {
		wp_cache_flush();
	}

	wp_send_json_success(
		array(
			'results' => $results,
			'after'   => $after,
			'done'     => count( $ids ) < 3,
			'progress' => count( $ids ),
		)
	);
}
add_action( 'wp_ajax_cb_hts_js_2026_convert_media', 'cb_hts_js_2026_convert_media_ajax' );

/**
 * Leftover JPEG/PNG files sitting next to a converted attachment's WebP.
 *
 * Finds "<stem>.jpg|jpeg|png", "<stem>-scaled.*" and "<stem>-WxH.*" (and the
 * scaled variants) in the WebP's folder. Never returns a file that is itself
 * some attachment's main file.
 *
 * @param int $id Attachment ID (image/webp).
 * @return string[] Absolute paths.
 */
function cb_hts_js_2026_convert_media_leftovers( $id ) {
	global $wpdb;

	$file = get_attached_file( $id );
	if ( ! $file || ! preg_match( '/\.webp$/i', $file ) || ! file_exists( $file ) ) {
		return array();
	}

	$dir  = dirname( $file );
	$stem = preg_replace( '/\.webp$/i', '', basename( $file ) );
	$re   = '/^' . preg_quote( $stem, '/' ) . '(-scaled)?(-\d+x\d+)?\.(jpe?g|png)$/i';

	$found = array();
	foreach ( (array) scandir( $dir ) as $name ) {
		if ( ! preg_match( $re, $name ) ) {
			continue;
		}
		$abs = $dir . '/' . $name;
		$rel = cb_hts_js_2026_convert_media_rel( $abs );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$in_use = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", $rel ) );
		if ( ! $in_use && is_file( $abs ) ) {
			$found[] = $abs;
		}
	}
	return $found;
}

/**
 * AJAX: remove (or list) leftover originals for the next batch of WebP attachments.
 *
 * @return void
 */
function cb_hts_js_2026_convert_media_cleanup_ajax() {
	check_ajax_referer( 'cb_hts_js_2026_convert_media' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Not allowed.', 403 );
	}

	global $wpdb;
	// phpcs:disable WordPress.Security.NonceVerification -- verified above.
	$after = isset( $_POST['after'] ) ? absint( $_POST['after'] ) : 0;
	$dry   = ! empty( $_POST['dry'] ) && '0' !== $_POST['dry'];
	// phpcs:enable

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type = 'image/webp' AND ID > %d ORDER BY ID ASC LIMIT 20", $after ) ) );

	$results = array();
	foreach ( $ids as $id ) {
		$after = $id;
		foreach ( cb_hts_js_2026_convert_media_leftovers( $id ) as $abs ) {
			$bytes = filesize( $abs );
			if ( ! $dry ) {
				wp_delete_file( $abs );
			}
			$results[] = array(
				'id'      => $id,
				'title'   => cb_hts_js_2026_convert_media_rel( $abs ),
				'status'  => 'converted',
				'message' => $dry ? 'would delete' : 'deleted',
				'saved'   => $bytes,
			);
		}
	}

	wp_send_json_success(
		array(
			'results'  => $results,
			'after'    => $after,
			'done'     => count( $ids ) < 20,
			'progress' => count( $ids ),
		)
	);
}
add_action( 'wp_ajax_cb_hts_js_2026_convert_media_cleanup', 'cb_hts_js_2026_convert_media_cleanup_ajax' );

/**
 * Register the Tools page.
 *
 * @return void
 */
function cb_hts_js_2026_convert_media_menu() {
	add_management_page( 'Convert Media to WebP', 'Convert Media to WebP', 'manage_options', 'cb-convert-media', 'cb_hts_js_2026_convert_media_page' );
}
add_action( 'admin_menu', 'cb_hts_js_2026_convert_media_menu' );

/**
 * Render the Tools page.
 *
 * @return void
 */
function cb_hts_js_2026_convert_media_page() {
	$total     = count( cb_hts_js_2026_convert_media_ids() );
	$supported = cb_hts_js_2026_webp_supported();
	?>
	<div class="wrap">
		<h1>Convert Media to WebP</h1>
		<?php
		if ( ! $supported ) {
			?>
		<div class="notice notice-error"><p>This server's PHP cannot write WebP (it needs Imagick with WebP, or GD built with WebP), so conversion is unavailable.</p></div>
			<?php
		} else {
			?>
		<p><strong><?php echo esc_html( number_format_i18n( $total ) ); ?></strong> JPEG/PNG image(s) in the Media Library. Each is converted to WebP (capped at 2560px on the longest edge), sub-sizes are regenerated, and every URL in posts, post meta, options and term meta is updated. Images where WebP wouldn't be smaller are left alone.</p>
		<p><strong>Back up the database and the uploads folder first.</strong> Run a dry run to see what would change.</p>
		<p>
			<label><input type="checkbox" id="cb-cm-dry" checked> Dry run (change nothing, just report)</label><br>
			<label><input type="checkbox" id="cb-cm-delete"> Delete the original JPEG/PNG files after converting (cannot be undone, and only possible on the run that converts them)</label>
		</p>
		<p><button type="button" class="button button-primary" id="cb-cm-start">Start conversion</button></p>

		<h2>Already converted without deleting the originals?</h2>
		<p>If you ran the conversion without "Delete originals", the old JPEG/PNG files (and their old sizes) are still in <code>uploads/</code>, unused. This finds them next to each converted image's WebP and removes them. It never touches a file that is itself a Media Library item's main file.</p>
		<p><label><input type="checkbox" id="cb-cm-cleandry" checked> Dry run (list the files, delete nothing)</label></p>
		<p><button type="button" class="button" id="cb-cm-clean">Remove leftover originals</button></p>

		<p id="cb-cm-status"></p>
		<progress id="cb-cm-bar" value="0" max="1" style="width:100%;max-width:40rem;display:none"></progress>
		<pre id="cb-cm-log" style="max-height:24rem;overflow:auto;background:#fff;border:1px solid #c3c4c7;padding:8px;display:none"></pre>
		<script>
		(function () {
			var ajax = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
			var nonce = <?php echo wp_json_encode( wp_create_nonce( 'cb_hts_js_2026_convert_media' ) ); ?>;
			var total = <?php echo (int) $total; ?>;
			var btns = [document.getElementById('cb-cm-start'), document.getElementById('cb-cm-clean')];
			var bar = document.getElementById('cb-cm-bar');
			var log = document.getElementById('cb-cm-log');
			var status = document.getElementById('cb-cm-status');
			var fmt = function (b) { return b > 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.round(b / 1024) + ' KB'; };

			function run(action, params, verbs) {
				btns.forEach(function (b) { b.disabled = true; });
				bar.style.display = ''; log.style.display = ''; log.textContent = ''; bar.value = 0;
				bar.max = verbs.max || 1;
				var seen = 0, hit = 0, skipped = 0, saved = 0;
				var step = function (after) {
					var body = new URLSearchParams(Object.assign({ action: action, _ajax_nonce: nonce, after: after }, params));
					fetch(ajax, { method: 'POST', body: body, credentials: 'same-origin' })
						.then(function (r) { return r.json(); })
						.then(function (res) {
							if (!res.success) { throw new Error(res.data || 'Request failed'); }
							res.data.results.forEach(function (r) {
								if (r.status === 'converted') { hit++; saved += r.saved; } else { skipped++; }
								log.textContent += (verbs.showId ? '#' + r.id + ' ' : '') + r.title + ' — ' + r.message + (r.status === 'converted' ? ' (' + fmt(r.saved) + ')' : '') + '\n';
							});
							seen += res.data.progress;
							bar.value = seen;
							status.textContent = seen + ' checked';
							log.scrollTop = log.scrollHeight;
							if (res.data.done) {
								status.textContent = verbs.summary(hit, skipped, saved);
								btns.forEach(function (b) { b.disabled = false; });
							} else {
								step(res.data.after);
							}
						})
						.catch(function (e) { status.textContent = 'Stopped: ' + e.message + ' — safe to re-run.'; btns.forEach(function (b) { b.disabled = false; }); });
				};
				step(0);
			}

			btns[0].addEventListener('click', function () {
				var dry = document.getElementById('cb-cm-dry').checked;
				var del = document.getElementById('cb-cm-delete').checked;
				if (!dry && !confirm('Convert all images now' + (del ? ' and DELETE the originals' : '') + '? Make sure you have a backup.')) { return; }
				run('cb_hts_js_2026_convert_media', { dry: dry ? 1 : 0, delete: del ? 1 : 0 }, {
					max: total, showId: true,
					summary: function (c, s, b) { return (dry ? 'Dry run complete: would convert ' : 'Done: converted ') + c + ', skipped ' + s + ', ' + fmt(b) + ' saved.'; }
				});
			});

			btns[1].addEventListener('click', function () {
				var dry = document.getElementById('cb-cm-cleandry').checked;
				if (!dry && !confirm('Permanently delete the leftover JPEG/PNG originals? This cannot be undone.')) { return; }
				run('cb_hts_js_2026_convert_media_cleanup', { dry: dry ? 1 : 0 }, {
					max: <?php echo (int) ( wp_count_attachments( 'image/webp' )->{'image/webp'} ?? 0 ); ?>, showId: false,
					summary: function (c, s, b) { return (dry ? 'Dry run complete: ' + c + ' file(s) would be deleted, ' : 'Done: ' + c + ' file(s) deleted, ') + fmt(b) + ' freed.'; }
				});
			});
		})();
		</script>
			<?php
		}
		?>
	</div>
	<?php
}
