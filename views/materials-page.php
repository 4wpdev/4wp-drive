<?php
/**
 * Materials: what to work on next. One state at a time, closest to completion first.
 *
 * @package ForWP\Drive
 */

use ForWP\Drive\Admin\GitHub_Settings;
use ForWP\Drive\Package\Package_Overview;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- View template locals.

$groups          = isset( $groups ) && is_array( $groups ) ? $groups : Package_Overview::by_group( array() );
$state           = isset( $state ) ? (string) $state : Package_Overview::GROUP_ALL;
$section         = isset( $section ) ? (string) $section : '';
$materials_error = isset( $materials_error ) ? (string) $materials_error : '';
$last_sync       = isset( $last_sync ) ? (string) $last_sync : '';
$can_sync        = ! empty( $can_sync );
$base_url        = admin_url( 'admin.php?page=forwp-drive-analytics' );
$github          = GitHub_Settings::get_public();
$first_rows      = in_array( $state, array( Package_Overview::GROUP_IN_PROGRESS, Package_Overview::GROUP_OFF_SITE ), true ) ? 6 : 20;

$state_url = static function ( string $key, string $name = '' ) use ( $base_url ): string {
	$args = array( 'state' => $key );
	if ( '' !== $name ) {
		$args['section'] = rawurlencode( $name );
	}

	return add_query_arg( $args, $base_url );
};

$all        = Package_Overview::all( $groups );
$state_tabs = array(
	Package_Overview::GROUP_ALL         => __( 'All', '4wp-drive' ),
	Package_Overview::GROUP_OFF_SITE    => __( 'Not published', '4wp-drive' ),
	Package_Overview::GROUP_IN_PROGRESS => __( 'Cross-posting', '4wp-drive' ),
	Package_Overview::GROUP_DONE        => __( 'Completed', '4wp-drive' ),
	Package_Overview::GROUP_NO_NETWORKS => __( 'No networks', '4wp-drive' ),
);

$rows     = Package_Overview::GROUP_ALL === $state ? $all : $groups[ $state ];
$sections = array_count_values( array_filter( array_map( array( Package_Overview::class, 'section' ), $rows ) ) );
arsort( $sections );
$all_count = count( $rows );

if ( ! isset( $sections[ $section ] ) ) {
	$section = '';
}
if ( '' !== $section ) {
	$rows = array_values(
		array_filter(
			$rows,
			static function ( array $row ) use ( $section ): bool {
				return Package_Overview::section( $row ) === $section;
			}
		)
	);
}

// Split the current state into lists: [ title, hint, rows ].
$lists = array();
$split = static function ( array $items, callable $test ): array {
	$yes = array_values( array_filter( $items, $test ) );
	$no  = array_values(
		array_filter(
			$items,
			static function ( array $row ) use ( $test ): bool {
				return ! $test( $row );
			}
		)
	);

	return array( $yes, $no );
};

if ( Package_Overview::GROUP_IN_PROGRESS === $state ) {
	list( $near, $far ) = $split(
		$rows,
		static function ( array $row ): bool {
			return count( Package_Overview::remaining( $row['networks'] ) ) <= Package_Overview::ALMOST_DONE_MAX;
		}
	);
	$lists[]            = array(
		__( 'Almost done', '4wp-drive' ),
		/* translators: %d: number of networks. */
		sprintf( _n( '%d network left at most', '%d networks left at most', Package_Overview::ALMOST_DONE_MAX, '4wp-drive' ), Package_Overview::ALMOST_DONE_MAX ),
		$near,
	);
	$lists[]            = array(
		__( 'The rest', '4wp-drive' ),
		/* translators: %d: number of networks. */
		sprintf( _n( '%d network left or more', '%d networks left or more', Package_Overview::ALMOST_DONE_MAX + 1, '4wp-drive' ), Package_Overview::ALMOST_DONE_MAX + 1 ),
		$far,
	);
} elseif ( Package_Overview::GROUP_OFF_SITE === $state ) {
	list( $imported, $waiting ) = $split(
		$rows,
		static function ( array $row ): bool {
			return $row['post_id'] > 0;
		}
	);
	$lists[]                    = array( __( 'Imported', '4wp-drive' ), __( 'the post exists, not published yet', '4wp-drive' ), $imported );
	$lists[]                    = array( __( 'Not imported', '4wp-drive' ), __( 'only in the hub', '4wp-drive' ), $waiting );
} else {
	$lists[] = array( $state_tabs[ $state ] ?? __( 'No meta.json', '4wp-drive' ), '', $rows );
}

$next_step = static function ( array $row ): string {
	if ( Package_Overview::SITE_SCHEDULED === $row['site'] ) {
		return __( 'Scheduled', '4wp-drive' );
	}
	if ( Package_Overview::SITE_PUBLISHED === $row['site'] ) {
		return __( 'Published', '4wp-drive' );
	}

	return $row['post_id'] ? __( 'Publish the post', '4wp-drive' ) : __( 'Import to the site', '4wp-drive' );
};

$render_row = static function ( array $row ) use ( $github, $next_step, $state, $state_tabs ): void {
	$cross      = $row['crosspost'];
	$left       = array_map( array( Package_Overview::class, 'network_label' ), Package_Overview::remaining( $row['networks'] ) );
	$group      = Package_Overview::group( $row );
	$is_net     = Package_Overview::SITE_PUBLISHED === $row['site'] && $cross['total'] > 0;
	$with_state = Package_Overview::GROUP_ALL === $state;
	$edit       = $row['post_id'] ? (string) get_edit_post_link( $row['post_id'], 'raw' ) : '';
	$view       = 'publish' === get_post_status( $row['post_id'] ) ? (string) get_permalink( $row['post_id'] ) : $row['url'];
	$folder     = $row['has_meta']
		? 'https://github.com/' . $github['owner'] . '/' . $github['repo'] . '/tree/' . $github['branch'] . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $row['path'] ) ) )
		: '';
	$posted     = array_filter(
		$row['networks'],
		static function ( array $network ): bool {
			return 'posted' === $network['status'];
		}
	);
	?>
	<details class="forwp-drive-materials__item<?php echo $is_net ? '' : ' is-simple'; ?><?php echo $with_state ? ' has-state' : ''; ?>">
		<summary>
			<span class="forwp-drive-materials__title"><?php echo esc_html( $row['title'] ); ?></span>
			<?php if ( $with_state ) : ?>
				<span class="forwp-drive-materials__state is-<?php echo esc_attr( $group ); ?>"><?php echo esc_html( $state_tabs[ $group ] ); ?></span>
			<?php endif; ?>
			<?php if ( $is_net ) : ?>
				<span class="forwp-drive-materials__bar" aria-hidden="true"><i style="width:<?php echo esc_attr( (string) round( 100 * $cross['posted'] / $cross['total'] ) ); ?>%"></i></span>
				<span class="forwp-drive-materials__count">
					<?php
					/* translators: 1: posted networks, 2: all networks. */
					echo esc_html( sprintf( __( '%1$d of %2$d', '4wp-drive' ), $cross['posted'], $cross['total'] ) );
					?>
				</span>
				<span>
					<?php if ( ! empty( $left ) ) : ?>
						<?php esc_html_e( 'Left:', '4wp-drive' ); ?>
						<strong>
							<?php
							echo esc_html(
								count( $left ) <= Package_Overview::ALMOST_DONE_MAX
									? implode( ', ', $left )
									/* translators: %d: number of networks. */
									: sprintf( _n( '%d network', '%d networks', count( $left ), '4wp-drive' ), count( $left ) )
							);
							?>
						</strong>
					<?php endif; ?>
				</span>
			<?php else : ?>
				<strong><?php echo esc_html( $next_step( $row ) ); ?></strong>
			<?php endif; ?>
		</summary>
		<dl class="forwp-drive-materials__details">
			<?php if ( $row['invalid'] ) : ?>
				<dt><?php esc_html_e( 'Error', '4wp-drive' ); ?></dt>
				<dd><?php esc_html_e( 'meta.json is not valid JSON.', '4wp-drive' ); ?></dd>
			<?php endif; ?>
			<?php if ( ! empty( $left ) ) : ?>
				<dt><?php esc_html_e( 'Left', '4wp-drive' ); ?></dt>
				<dd>
					<?php foreach ( $left as $label ) : ?>
						<span class="forwp-drive-materials__todo"><?php echo esc_html( $label ); ?></span>
					<?php endforeach; ?>
				</dd>
			<?php endif; ?>
			<?php if ( ! empty( $posted ) ) : ?>
				<dt><?php esc_html_e( 'Posted', '4wp-drive' ); ?></dt>
				<dd>
					<?php
					$items = array();
					foreach ( $posted as $key => $network ) {
						$label   = esc_html( Package_Overview::network_label( (string) $key ) );
						$items[] = '' !== $network['url'] ? '<a href="' . esc_url( $network['url'] ) . '" target="_blank" rel="noopener">' . $label . '</a>' : $label;
					}
					echo implode( ', ', $items ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
					?>
				</dd>
			<?php endif; ?>
			<dt><?php esc_html_e( 'Site', '4wp-drive' ); ?></dt>
			<dd>
				<?php if ( '' !== $edit ) : ?>
					<a href="<?php echo esc_url( $edit ); ?>"><?php esc_html_e( 'Edit post', '4wp-drive' ); ?></a>
				<?php elseif ( Package_Overview::SITE_UNPUBLISHED === $row['site'] ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=forwp-drive-inbox' ) ); ?>"><?php esc_html_e( 'Open Incoming', '4wp-drive' ); ?></a>
				<?php endif; ?>
				<?php if ( Package_Overview::SITE_PUBLISHED === $row['site'] && '' !== $view ) : ?>
					<a href="<?php echo esc_url( $view ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View', '4wp-drive' ); ?></a>
				<?php endif; ?>
			</dd>
			<dt><?php esc_html_e( 'Folder', '4wp-drive' ); ?></dt>
			<dd>
				<?php if ( '' !== $folder ) : ?>
					<a href="<?php echo esc_url( $folder ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $row['path'] ); ?></a>
				<?php else : ?>
					<?php echo esc_html( $row['path'] ); ?>
				<?php endif; ?>
			</dd>
		</dl>
	</details>
	<?php
};
?>
<div class="wrap forwp-drive-admin-shell forwp-drive-materials">
	<div class="forwp-drive-materials__head">
		<h1><?php esc_html_e( 'Materials', '4wp-drive' ); ?></h1>
		<div class="forwp-drive-materials__sync">
			<span>
				<?php
				$synced = '' !== $last_sync
					? wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), (int) strtotime( $last_sync . ' UTC' ) )
					: __( 'never', '4wp-drive' );
				/* translators: %s: date and time of the last sync. */
				echo esc_html( sprintf( __( 'Last sync: %s', '4wp-drive' ), $synced ) );
				?>
			</span>
			<?php if ( $can_sync ) : ?>
				<button type="button" class="button button-primary" id="forwp-drive-materials-sync"
					data-busy="<?php esc_attr_e( 'Syncing…', '4wp-drive' ); ?>"
					data-error="<?php esc_attr_e( 'Sync failed.', '4wp-drive' ); ?>"><?php esc_html_e( 'Sync from Drive', '4wp-drive' ); ?></button>
			<?php endif; ?>
		</div>
	</div>
	<div class="notice notice-error inline" id="forwp-drive-materials-sync-error" role="alert" hidden><p></p></div>

	<?php if ( '' !== $materials_error ) : ?>
		<div class="notice notice-warning inline"><p>
			<?php
			/* translators: %s: error message. */
			echo esc_html( sprintf( __( 'GitHub did not answer, the last known state is shown. %s', '4wp-drive' ), $materials_error ) );
			?>
		</p></div>
	<?php endif; ?>

	<div class="forwp-drive-materials__bar-row">
		<nav class="forwp-drive-materials__tabs" aria-label="<?php esc_attr_e( 'State', '4wp-drive' ); ?>">
			<?php foreach ( $state_tabs as $key => $label ) : ?>
				<a href="<?php echo esc_url( $state_url( $key ) ); ?>"<?php echo $state === $key ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?> <strong><?php echo esc_html( number_format_i18n( count( Package_Overview::GROUP_ALL === $key ? $all : $groups[ $key ] ) ) ); ?></strong></a>
			<?php endforeach; ?>
		</nav>
		<nav class="forwp-drive-materials__links" aria-label="<?php esc_attr_e( 'More lists', '4wp-drive' ); ?>">
			<?php if ( ! empty( $groups[ Package_Overview::GROUP_NO_META ] ) ) : ?>
				<a href="<?php echo esc_url( $state_url( Package_Overview::GROUP_NO_META ) ); ?>"<?php echo Package_Overview::GROUP_NO_META === $state ? ' aria-current="page"' : ''; ?>><?php echo esc_html( __( 'No meta.json', '4wp-drive' ) . ' (' . number_format_i18n( count( $groups[ Package_Overview::GROUP_NO_META ] ) ) . ')' ); ?></a>
			<?php endif; ?>
			<a href="<?php echo esc_url( add_query_arg( 'view', 'log', $base_url ) ); ?>"><?php esc_html_e( 'Import log', '4wp-drive' ); ?></a>
		</nav>
	</div>

	<div class="forwp-drive-materials__body">
		<nav class="forwp-drive-materials__sections" aria-label="<?php esc_attr_e( 'Sections', '4wp-drive' ); ?>">
			<h2><?php esc_html_e( 'Sections', '4wp-drive' ); ?></h2>
			<a href="<?php echo esc_url( $state_url( $state ) ); ?>"<?php echo '' === $section ? ' aria-current="page"' : ''; ?>><?php esc_html_e( 'All', '4wp-drive' ); ?> <span><?php echo esc_html( number_format_i18n( $all_count ) ); ?></span></a>
			<?php foreach ( $sections as $name => $count ) : ?>
				<a href="<?php echo esc_url( $state_url( $state, (string) $name ) ); ?>"<?php echo (string) $name === $section ? ' aria-current="page"' : ''; ?>><?php echo esc_html( (string) $name ); ?> <span><?php echo esc_html( number_format_i18n( $count ) ); ?></span></a>
			<?php endforeach; ?>
		</nav>

		<div>
			<?php if ( empty( $rows ) ) : ?>
				<div class="forwp-drive-materials__list"><p class="forwp-drive-materials__empty"><?php esc_html_e( 'Nothing here yet.', '4wp-drive' ); ?></p></div>
			<?php endif; ?>
			<?php foreach ( $lists as $list ) : ?>
				<?php
				if ( empty( $list[2] ) ) {
					continue;
				}
				$rest = array_slice( $list[2], $first_rows );
				$hint = ( '' !== $list[1] ? $list[1] . ' · ' : '' ) . number_format_i18n( count( $list[2] ) );
				?>
				<h2><?php echo esc_html( $list[0] ); ?> <small><?php echo esc_html( $hint ); ?></small></h2>
				<div class="forwp-drive-materials__list">
					<?php array_map( $render_row, array_slice( $list[2], 0, $first_rows ) ); ?>
					<?php if ( ! empty( $rest ) ) : ?>
						<details class="forwp-drive-materials__more">
							<summary>
								<?php
								/* translators: %s: number of materials. */
								echo esc_html( sprintf( __( 'Show %s more', '4wp-drive' ), number_format_i18n( count( $rest ) ) ) );
								?>
							</summary>
							<?php array_map( $render_row, $rest ); ?>
						</details>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		</div>
	</div>
</div>
