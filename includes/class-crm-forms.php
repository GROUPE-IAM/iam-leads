<?php
/**
 * Lecture des formulaires DÉFINIS dans le CRM (étape 2). Le CRM est la référence : le plugin va chercher les
 * définitions (GET /api/v1/site/forms, portée leads:read) et les met en cache. Lecture seule : aucune écriture
 * vers le CRM. Deux niveaux de cache :
 *  - un transient (cadence de rafraîchissement, posé par le cron d'E2) ;
 *  - une option durable (copie de secours) : si le CRM est muet (réseau, 5xx, jeton révoqué), on sert la
 *    dernière définition connue, jamais une page cassée.
 * Cache conditionnel par ETag (If-None-Match) : le CRM répond 304 quand rien n'a changé.
 *
 * @package IAM_Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class IAM_Leads_CRM_Forms {

	/** Option durable : dernière réponse connue (copie de secours). */
	const OPTION = 'iam_leads_crm_forms';

	/**
	 * Récupère les formulaires gérés du site depuis le CRM. En cas d'échec (adresse/jeton absent, réseau,
	 * code non 2xx, 304), renvoie la dernière définition connue (copie de secours). Met à jour le cache durable
	 * quand le CRM renvoie une liste fraîche (200).
	 *
	 * @param bool $force true pour ignorer l'ETag et forcer une réponse complète.
	 * @return array Liste de formulaires (schéma SiteForm du CRM), éventuellement vide.
	 */
	public static function fetch( $force = false ) {
		$base   = IAM_Leads_CRM_IamCrm::base_url();
		$token  = IAM_Leads_CRM_IamCrm::read_token();
		$cache  = (array) get_option( self::OPTION, array() );
		$connus = isset( $cache['forms'] ) && is_array( $cache['forms'] ) ? $cache['forms'] : array();

		if ( '' === $base ) {
			return $connus;
		}

		if ( '' === $token ) {
			// Adresse renseignée mais jeton de lecture absent : on le signale UNE fois (pas à chaque appel/cron).
			if ( false === get_transient( 'iam_leads_crm_read_token_manquant' ) ) {
				IAM_Leads_Logger::ajouter( 'crm', 'echec', __( 'Jeton de lecture (leads:read) absent : les formulaires du CRM ne peuvent pas être récupérés.', 'iam-leads' ) );
				set_transient( 'iam_leads_crm_read_token_manquant', 1, DAY_IN_SECONDS );
			}

			return $connus;
		}

		$entetes = array(
			'Authorization' => 'Bearer ' . $token,
			'Accept'        => 'application/json',
		);

		// ETag conditionnel : seulement si le dernier cache tenait sur une SEULE page (sinon un 304 sur la
		// première page masquerait un changement sur une page suivante). En pratique les sites ont peu de
		// formulaires : une page suffit, et le 304 économise la bande passante.
		$mono_page = empty( $cache['multi'] );
		if ( ! $force && $mono_page && ! empty( $cache['etag'] ) ) {
			$entetes['If-None-Match'] = $cache['etag'];
		}

		$reponse = wp_remote_get(
			$base . '/api/v1/site/forms?per_page=100',
			array(
				'timeout' => 8,
				'headers' => $entetes,
			)
		);

		if ( is_wp_error( $reponse ) ) {
			return $connus; // CRM injoignable : copie de secours.
		}

		$code = (int) wp_remote_retrieve_response_code( $reponse );

		if ( 304 === $code ) {
			return $connus; // rien n'a changé.
		}

		if ( $code < 200 || $code >= 300 ) {
			// 401/403/404/429… : on garde la dernière définition connue et on journalise.
			IAM_Leads_Logger::ajouter(
				'crm',
				'echec',
				sprintf(
					/* translators: %d : code HTTP */
					__( 'Lecture des formulaires du CRM : réponse %d (dernière définition conservée).', 'iam-leads' ),
					$code
				)
			);

			return $connus;
		}

		$corps = json_decode( wp_remote_retrieve_body( $reponse ), true );

		// B1 — On n'écrase JAMAIS la copie de secours avec une réponse 200 qui n'est pas la réponse attendue
		// (domaine expiré renvoyant une page parking HTML, proxy, etc.) : il faut un JSON valide avec `data`
		// en tableau ET `meta` cohérent (last_page). Sinon on journalise et on garde la dernière définition.
		if ( ! is_array( $corps ) || ! isset( $corps['data'] ) || ! is_array( $corps['data'] )
			|| ! isset( $corps['meta'] ) || ! is_array( $corps['meta'] ) || ! isset( $corps['meta']['last_page'] ) ) {
			IAM_Leads_Logger::ajouter( 'crm', 'echec', __( 'Lecture des formulaires du CRM : réponse inattendue (non reconnue comme la liste des formulaires) ; dernière définition conservée.', 'iam-leads' ) );

			return $connus;
		}

		$forms = $corps['data'];
		$pages = max( 1, (int) $corps['meta']['last_page'] );

		// Pages suivantes éventuelles (rare : le plafond de formulaires gérés est bas). Sans ETag pour ces pages.
		for ( $p = 2; $p <= $pages; $p++ ) {
			$suite = wp_remote_get(
				$base . '/api/v1/site/forms?per_page=100&page=' . $p,
				array(
					'timeout' => 8,
					'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ),
				)
			);

			$c = is_wp_error( $suite ) ? null : json_decode( wp_remote_retrieve_body( $suite ), true );

			// B2 — Une page suivante qui échoue rendrait la liste TRONQUÉE : on n'écrit alors rien (pas de
			// suppression de formulaires par accident) et on garde la dernière définition connue.
			if ( is_wp_error( $suite ) || 200 !== (int) wp_remote_retrieve_response_code( $suite )
				|| ! is_array( $c ) || ! isset( $c['data'] ) || ! is_array( $c['data'] ) ) {
				IAM_Leads_Logger::ajouter(
					'crm',
					'echec',
					sprintf(
						/* translators: %d : numéro de page */
						__( 'Lecture des formulaires du CRM : page %d indisponible ; liste partielle ignorée, dernière définition conservée.', 'iam-leads' ),
						$p
					)
				);

				return $connus;
			}

			$forms = array_merge( $forms, $c['data'] );
		}

		update_option(
			self::OPTION,
			array(
				'etag'       => (string) wp_remote_retrieve_header( $reponse, 'etag' ),
				'multi'      => $pages > 1,
				'forms'      => $forms,
				'fetched_at' => current_time( 'mysql' ),
			),
			false
		);

		return $forms;
	}

	/**
	 * Dernière définition connue, sans appel réseau (pour l'affichage). Sert de repli si le CRM est muet.
	 *
	 * @return array
	 */
	public static function cached() {
		$cache = (array) get_option( self::OPTION, array() );

		return isset( $cache['forms'] ) && is_array( $cache['forms'] ) ? $cache['forms'] : array();
	}

	/**
	 * Métadonnées du cache durable (ETag, date de dernière récupération, multi-pages), sans appel réseau.
	 *
	 * @return array{etag:string,multi:bool,fetched_at:string}
	 */
	public static function meta() {
		$cache = (array) get_option( self::OPTION, array() );

		return array(
			'etag'       => isset( $cache['etag'] ) ? (string) $cache['etag'] : '',
			'multi'      => ! empty( $cache['multi'] ),
			'fetched_at' => isset( $cache['fetched_at'] ) ? (string) $cache['fetched_at'] : '',
		);
	}

	/**
	 * Le plugin est-il configuré pour lire les formulaires du CRM (adresse ET jeton de lecture présents) ?
	 *
	 * @return bool
	 */
	public static function is_configured() {
		return '' !== IAM_Leads_CRM_IamCrm::base_url() && '' !== IAM_Leads_CRM_IamCrm::read_token();
	}

	/**
	 * Rafraîchissement périodique (cron WordPress). On ignore l'ETag pour que la copie de secours soit
	 * réellement renouvelée à chaque passage, sans jamais écraser la dernière définition connue par une
	 * réponse inattendue (fetch gère déjà tous les cas d'échec). Aucun effet si l'adresse ou le jeton de
	 * lecture manque (fetch renvoie alors la dernière définition connue).
	 *
	 * @return void
	 */
	public static function cron_sync() {
		self::fetch( true );

		// Recopie des définitions fraîches vers les formulaires locaux (E3). Sans effet tant que le module
		// « Utiliser les formulaires du CRM » n'est pas activé.
		if ( class_exists( 'IAM_Leads_CRM_Sync' ) ) {
			IAM_Leads_CRM_Sync::synchroniser();
		}
	}
}
