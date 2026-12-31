<?php
/**
 * Liste (lecture seule) des formulaires DÉFINIS dans le CRM et récupérés par le plugin (E2). Le CRM est la
 * référence unique : cette page montre la dernière définition connue (copie de secours durable), rafraîchie
 * toutes les heures par le cron et à la demande par le bouton « Rafraîchir ». Aucune écriture vers le CRM,
 * aucun effet sur le site public.
 *
 * Variables fournies par IAM_Leads_Admin_Menu::page_crm_forms() :
 *
 * @var array      $forms     Formulaires gérés (schéma SiteForm du CRM : slug, external_ref, title, destination, version, fields).
 * @var array      $meta      Métadonnées du cache (etag, multi, fetched_at).
 * @var bool       $configure Adresse + jeton de lecture présents.
 * @var int|false  $prochain  Timestamp du prochain passage du cron, ou false.
 *
 * @package IAM_Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$url_reglages = admin_url( 'admin.php?page=iam-leads-settings#iam-p-crm' );
$bouton       = sprintf(
	'<form method="post" action="%1$s" style="margin:0;">%2$s<input type="hidden" name="action" value="iam_refresh_crm_forms"><button type="submit" class="iam-adm-btn"><span class="dashicons dashicons-update" aria-hidden="true"></span> %3$s</button></form>',
	esc_url( admin_url( 'admin-post.php' ) ),
	wp_nonce_field( 'iam_refresh_crm_forms', '_wpnonce', true, false ),
	esc_html__( 'Rafraîchir maintenant', 'iam-leads' )
);
?>
<div class="wrap iam-wrap">
	<?php
	IAM_Leads_Admin_Menu::entete(
		__( 'Captation', 'iam-leads' ),
		__( 'Formulaires du CRM', 'iam-leads' ),
		$bouton,
		esc_html__( 'Ces formulaires sont définis dans le CRM (IAM CRM → Intégrations). Le plugin les récupère en lecture seule et les met en cache ; ils se rafraîchissent automatiquement toutes les heures.', 'iam-leads' )
	);
	?>

	<?php IAM_Leads_Admin_Menu::notice(); ?>

	<?php if ( ! $configure ) : ?>
		<div class="notice notice-info">
			<p>
				<?php
				printf(
					/* translators: %s : lien vers les réglages CRM */
					wp_kses_post( __( 'Pour récupérer les formulaires du CRM, renseignez l\'adresse du CRM et un jeton de lecture (portée <code>leads:read</code>) dans %s.', 'iam-leads' ) ),
					'<a href="' . esc_url( $url_reglages ) . '">' . esc_html__( 'Réglages → CRM', 'iam-leads' ) . '</a>'
				);
				?>
			</p>
		</div>
	<?php endif; ?>

	<p class="description" style="margin:8px 0 16px;">
		<?php
		if ( ! empty( $meta['fetched_at'] ) ) {
			printf(
				/* translators: %s : date de dernière récupération */
				esc_html__( 'Dernière récupération : %s.', 'iam-leads' ),
				esc_html( mysql2date( 'd/m/Y H:i', $meta['fetched_at'] ) )
			);
		} else {
			esc_html_e( 'Aucune récupération pour l\'instant.', 'iam-leads' );
		}

		if ( $prochain ) {
			echo ' ';
			printf(
				/* translators: %s : délai avant le prochain passage automatique */
				esc_html__( 'Prochain rafraîchissement automatique dans %s.', 'iam-leads' ),
				esc_html( human_time_diff( time(), $prochain ) )
			);
		}
		?>
	</p>

	<div class="iam-adm-list">
		<?php if ( empty( $forms ) ) : ?>
			<div class="iam-adm-empty">
				<span class="dashicons dashicons-feedback" aria-hidden="true"></span>
				<p><?php esc_html_e( 'Aucun formulaire géré par le CRM pour l\'instant.', 'iam-leads' ); ?></p>
			</div>
		<?php endif; ?>

		<?php foreach ( (array) $forms as $form ) : ?>
			<?php
			$slug        = isset( $form['slug'] ) ? (string) $form['slug'] : '';
			$titre       = isset( $form['title'] ) ? (string) $form['title'] : $slug;
			$ref         = isset( $form['external_ref'] ) ? (string) $form['external_ref'] : '';
			$version     = isset( $form['version'] ) ? (int) $form['version'] : 1;
			$destination = ( isset( $form['destination'] ) && 'newsletter' === $form['destination'] ) ? 'newsletter' : 'prospects';
			$nb_champs   = isset( $form['fields'] ) && is_array( $form['fields'] ) ? count( $form['fields'] ) : 0;

			// Un formulaire sans slug ne peut pas être affiché par shortcode : on l'ignore (défense).
			if ( '' === $slug ) {
				continue;
			}
			?>
			<article class="iam-adm-row">
				<span class="iam-adm-row__thumb" aria-hidden="true">
					<span class="dashicons <?php echo 'newsletter' === $destination ? 'dashicons-email' : 'dashicons-groups'; ?>"></span>
				</span>
				<div class="iam-adm-row__main">
					<p class="iam-adm-row__meta">
						<span class="iam-adm-pill">
							<?php echo 'newsletter' === $destination ? esc_html__( 'Newsletter', 'iam-leads' ) : esc_html__( 'Prospects', 'iam-leads' ); ?>
						</span>
						<span>
							<?php
							/* translators: %d : numéro de version */
							echo esc_html( sprintf( __( 'v%d', 'iam-leads' ), $version ) );
							?>
						</span>
						<?php if ( '' !== $ref ) : ?>
							<span>
								<?php
								/* translators: %s : référence externe (id local du formulaire du plugin) */
								echo esc_html( sprintf( __( 'réf. %s', 'iam-leads' ), $ref ) );
								?>
							</span>
						<?php endif; ?>
					</p>
					<h2 class="iam-adm-row__title"><?php echo esc_html( $titre ); ?></h2>
					<p class="iam-adm-row__facts">
						<span>
							<?php
							/* translators: %d : nombre de champs */
							echo esc_html( sprintf( _n( '%d champ', '%d champs', $nb_champs, 'iam-leads' ), $nb_champs ) );
							?>
						</span>
						<button type="button" class="iam-copiable" title="<?php esc_attr_e( 'Copier le shortcode', 'iam-leads' ); ?>">[iam_form slug="<?php echo esc_attr( $slug ); ?>"]</button>
						<?php if ( '' !== $ref ) : ?>
							<button type="button" class="iam-copiable" title="<?php esc_attr_e( 'Ancien shortcode, toujours valide', 'iam-leads' ); ?>">[iam_form id="<?php echo esc_attr( $ref ); ?>"]</button>
						<?php endif; ?>
					</p>
				</div>
			</article>
		<?php endforeach; ?>
	</div>
</div>
