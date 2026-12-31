<?php
/**
 * Synchronisation des formulaires DÉFINIS dans le CRM vers des formulaires LOCAUX (étape E3, modèle « option B »
 * décidé le 31/12/2026). Le CRM est la référence ; le plugin TIRE les définitions (cache E2) et les recopie dans
 * des formulaires locaux, puis le rendu et la soumission passent par le formulaire local habituel. Avantages :
 *  - les réglages d'envoi (accusé de réception, plaquette, destinataires, langue) restent LOCAUX, attachés au
 *    formulaire local — la synchro ne les touche jamais ;
 *  - l'ancien shortcode `[iam_form id="N"]` continue de marcher (N = external_ref renvoyé par le CRM) ;
 *  - le site fonctionne même si le CRM est en panne (copie locale).
 *
 * Sûreté (non négociable) :
 *  - rien ne se passe tant que le réglage « Utiliser les formulaires du CRM » n'est pas activé (désactivé par
 *    défaut) : fusionner le code ne change rien sur le site ;
 *  - on n'écrit sur un formulaire local EXISTANT que s'il est explicitement mappé (external_ref du CRM, ou carte
 *    déjà établie pour ce slug) ; jamais sur un formulaire créé à la main sans mapping ;
 *  - on ne SUPPRIME jamais un formulaire local ;
 *  - en cas d'anomalie (cache vide, formulaire sans champ exploitable), on conserve l'existant (repli).
 *
 * @package IAM_Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class IAM_Leads_CRM_Sync {

	/** Carte durable slug => { id, external_ref, version, destination } des formulaires synchronisés. */
	const OPTION_MAP = 'iam_leads_crm_form_map';

	/* =====================================================================
	 * Conversion pure (aucune dépendance à WordPress — couverte par les tests)
	 * ================================================================== */

	/**
	 * Type de champ CRM → type de champ du plugin. Un type inconnu devient « text » (jamais perdu).
	 *
	 * @param mixed $crm_type Type servi par le CRM.
	 * @return string
	 */
	public static function type_plugin( $crm_type ) {
		$t = is_string( $crm_type ) ? $crm_type : '';

		if ( 'programme' === $t ) {
			return 'select'; // une formation se choisit dans une liste déroulante.
		}
		if ( 'telephone' === $t ) {
			return 'tel';
		}

		$connus = array( 'nom', 'text', 'email', 'tel', 'select', 'radio', 'checkbox', 'textarea', 'date', 'hidden', 'acceptance', 'etape' );

		return in_array( $t, $connus, true ) ? $t : 'text';
	}

	/**
	 * Donnée visée (maps_to) du CRM → correspondance du plugin, si elle est reconnue, sinon chaîne vide.
	 * Un champ « programme » est toujours relié à la colonne programme.
	 *
	 * @param mixed $crm_type Type CRM.
	 * @param mixed $maps_to  Donnée visée CRM.
	 * @return string
	 */
	public static function mapping_plugin( $crm_type, $maps_to ) {
		if ( 'programme' === $crm_type ) {
			return 'programme';
		}

		$connus = array( 'prenom', 'nom', 'email', 'telephone', 'pays', 'programme', 'niveau', 'contact_prefere', 'source', 'reseau_social', 'autre_source', 'consentement' );

		return ( is_string( $maps_to ) && in_array( $maps_to, $connus, true ) ) ? $maps_to : '';
	}

	/**
	 * Normalise une liste d'options CRM (chaînes, ou objets {value,label}) en chaînes pour le plugin, qui stocke
	 * une option comme une simple chaîne (valeur = libellé affiché). Pour un champ « programme », le CRM sert
	 * déjà {value: id, label: « CODE — Nom »} : on retient le libellé.
	 *
	 * @param mixed $options Options servies par le CRM.
	 * @return string[]
	 */
	public static function options_plugin( $options ) {
		$sortie = array();

		foreach ( (array) $options as $opt ) {
			if ( is_array( $opt ) ) {
				$libelle = isset( $opt['label'] ) ? $opt['label'] : ( isset( $opt['value'] ) ? $opt['value'] : '' );
			} else {
				$libelle = $opt;
			}

			$libelle = trim( (string) $libelle );
			if ( '' !== $libelle ) {
				$sortie[] = $libelle;
			}
		}

		return $sortie;
	}

	/**
	 * Un champ CRM → un champ du plugin (schéma de IAM_Leads_Form_Builder::default_champ()), ou null si le champ
	 * est inexploitable (ni clé ni libellé, hors séparateur). PURE : aucune fonction WordPress.
	 *
	 * @param array $field Champ servi par le CRM : { key, label, type, required, maps_to, options?, value?, description? }.
	 * @return array|null
	 */
	public static function champ_depuis_crm( array $field ) {
		$type_crm = isset( $field['type'] ) ? $field['type'] : 'text';
		$type     = self::type_plugin( $type_crm );
		$label    = isset( $field['label'] ) ? (string) $field['label'] : '';
		$name     = isset( $field['key'] ) ? (string) $field['key'] : '';

		// Un champ sans clé NI libellé (hors séparateur d'étape) ne peut pas être rendu.
		if ( 'etape' !== $type && '' === $name && '' === $label ) {
			return null;
		}

		$champ = array(
			'type'            => $type,
			'label'           => $label,
			'name'            => $name,
			'placeholder'     => '',
			'required'        => empty( $field['required'] ) ? 0 : 1,
			'options'         => array(),
			'width'           => 'full',
			'mapping'         => self::mapping_plugin( $type_crm, isset( $field['maps_to'] ) ? $field['maps_to'] : null ),
			'valeur'          => '',
			'description'     => '',
			'label_prenom'    => '',
			'label_nom'       => '',
			'condition_field' => '',
			'condition_value' => '',
		);

		if ( in_array( $type, array( 'select', 'radio', 'checkbox' ), true ) ) {
			$champ['options'] = self::options_plugin( isset( $field['options'] ) ? $field['options'] : array() );
		}

		if ( 'hidden' === $type ) {
			$champ['required'] = 0;
			if ( array_key_exists( 'value', $field ) ) {
				$champ['valeur'] = (string) $field['value'];
			}
		}

		if ( 'etape' === $type ) {
			$champ['required'] = 0;
			if ( array_key_exists( 'description', $field ) ) {
				$champ['description'] = (string) $field['description'];
			}
		}

		return $champ;
	}

	/**
	 * Définition locale { nom, champs[] } depuis un formulaire CRM. PURE.
	 *
	 * @param array $crm_form Formulaire CRM : { slug, title, fields[], … }.
	 * @return array{nom:string,champs:array}
	 */
	public static function definition_depuis_crm( array $crm_form ) {
		$champs = array();
		$fields = ( isset( $crm_form['fields'] ) && is_array( $crm_form['fields'] ) ) ? $crm_form['fields'] : array();

		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$champ = self::champ_depuis_crm( $field );
			if ( null !== $champ ) {
				$champs[] = $champ;
			}
		}

		$titre = isset( $crm_form['title'] ) ? trim( (string) $crm_form['title'] ) : '';
		if ( '' === $titre ) {
			$titre = isset( $crm_form['slug'] ) ? (string) $crm_form['slug'] : '';
		}

		return array(
			'nom'    => $titre,
			'champs' => $champs,
		);
	}

	/**
	 * Résout un slug vers l'id de formulaire LOCAL à partir d'une carte explicite. PURE. Renvoie 0 si le module
	 * est inactif (le site garde alors son comportement d'origine) ou si le slug est inconnu.
	 *
	 * @param array $map   Carte slug => { id, … }.
	 * @param mixed $slug  Slug recherché.
	 * @param bool  $actif Le module « formulaires du CRM » est-il activé ?
	 * @return int
	 */
	public static function resoudre_slug_dans( array $map, $slug, $actif ) {
		if ( ! $actif ) {
			return 0;
		}

		$slug = (string) $slug;

		return ( isset( $map[ $slug ]['id'] ) && (int) $map[ $slug ]['id'] > 0 ) ? (int) $map[ $slug ]['id'] : 0;
	}

	/**
	 * Construit le corps envoyé au CRM à partir du payload prospect complet (E4). PURE, donc testable.
	 *  - formulaire NON géré (ou module inactif) : $infos vaut null → on renvoie le payload d'origine, à l'identique ;
	 *  - formulaire géré « prospects » : on ajoute form_slug et consentement ;
	 *  - formulaire géré « newsletter » : on ne garde que l'identité minimale + consentement (jamais les données de
	 *    qualification d'un prospect : téléphone, programme, source, UTM…).
	 *
	 * @param array      $base         Payload prospect complet (lead_id, email, nom_complet, telephone, …, date_creation).
	 * @param array|null $infos        Infos du formulaire géré { slug, destination }, ou null.
	 * @param bool       $consentement Le consentement a-t-il été donné ?
	 * @return array
	 */
	public static function payload_envoi( array $base, $infos, $consentement ) {
		if ( ! is_array( $infos ) ) {
			return $base;
		}

		$slug = isset( $infos['slug'] ) ? (string) $infos['slug'] : '';

		if ( isset( $infos['destination'] ) && 'newsletter' === $infos['destination'] ) {
			return array(
				'lead_id'       => isset( $base['lead_id'] ) ? $base['lead_id'] : 0,
				'form_slug'     => $slug,
				'nom_complet'   => isset( $base['nom_complet'] ) ? $base['nom_complet'] : '',
				'email'         => isset( $base['email'] ) ? $base['email'] : '',
				'consentement'  => $consentement ? '1' : '',
				'date_creation' => isset( $base['date_creation'] ) ? $base['date_creation'] : '',
			);
		}

		$base['form_slug']    = $slug;
		$base['consentement'] = $consentement ? '1' : '';

		return $base;
	}

	/**
	 * Le visiteur a-t-il donné son consentement ? Cherche, dans les valeurs enregistrées du lead, un champ relié
	 * à la correspondance « consentement » dont la valeur est cochée. PURE.
	 *
	 * @param mixed $donnees Valeurs enregistrées (tableau de { label, valeur, mapping }).
	 * @return bool
	 */
	public static function consentement_depuis_donnees( $donnees ) {
		foreach ( (array) $donnees as $champ ) {
			if ( is_array( $champ ) && isset( $champ['mapping'] ) && 'consentement' === $champ['mapping'] ) {
				$valeur = isset( $champ['valeur'] ) ? trim( (string) $champ['valeur'] ) : '';
				if ( '' !== $valeur && '0' !== $valeur ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Infos d'un formulaire local géré par le CRM, pour l'envoi (E4) : son slug CRM et sa destination. Renvoie
	 * null si le module est inactif ou si le formulaire n'est pas géré — dans ce cas l'envoi garde EXACTEMENT son
	 * comportement d'origine (ni form_slug, ni traitement newsletter).
	 *
	 * @param int $local_form_id Identifiant du formulaire local.
	 * @return array{slug:string,destination:string}|null
	 */
	public static function infos_pour_formulaire( $local_form_id ) {
		if ( ! self::actif() ) {
			return null;
		}

		$id = (int) $local_form_id;

		foreach ( self::carte() as $slug => $entree ) {
			if ( isset( $entree['id'] ) && (int) $entree['id'] === $id ) {
				return array(
					'slug'        => (string) $slug,
					'destination' => ( isset( $entree['destination'] ) && 'newsletter' === $entree['destination'] ) ? 'newsletter' : 'prospects',
				);
			}
		}

		return null;
	}

	/* =====================================================================
	 * Intégration WordPress (non couverte par les tests hors WordPress)
	 * ================================================================== */

	/** Le module « Utiliser les formulaires du CRM » est-il activé ? Désactivé par défaut. */
	public static function actif() {
		return (bool) IAM_Leads::get_setting( 'crm_forms_actives', 0 );
	}

	/** Carte durable slug => { id, external_ref, version, destination }. */
	public static function carte() {
		$map = get_option( self::OPTION_MAP, array() );

		return is_array( $map ) ? $map : array();
	}

	/** Résout un slug vers l'id de formulaire local (lit la carte et l'état du module). */
	public static function resoudre_slug( $slug ) {
		return self::resoudre_slug_dans( self::carte(), $slug, self::actif() );
	}

	/** Un id de formulaire local est-il géré par le CRM (présent dans la carte) ? */
	public static function est_gere( $id ) {
		$id = (int) $id;

		foreach ( self::carte() as $entree ) {
			if ( isset( $entree['id'] ) && (int) $entree['id'] === $id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Synchronise les définitions du CRM (cache E2) vers des formulaires locaux. Sans effet si le module est
	 * désactivé ou si le cache est vide (repli : on ne touche à rien).
	 *
	 * @return array{synchronises:int,crees:int,ignores:int}
	 */
	public static function synchroniser() {
		$bilan = array(
			'synchronises' => 0,
			'crees'        => 0,
			'ignores'      => 0,
		);

		if ( ! self::actif() ) {
			return $bilan;
		}

		$forms = IAM_Leads_CRM_Forms::cached();
		if ( empty( $forms ) ) {
			return $bilan; // repli : aucune définition connue, on conserve l'existant.
		}

		$ancienne = self::carte();
		$nouvelle = array();

		foreach ( $forms as $crm ) {
			if ( ! is_array( $crm ) ) {
				++$bilan['ignores'];
				continue;
			}

			$slug = isset( $crm['slug'] ) ? (string) $crm['slug'] : '';
			if ( '' === $slug ) {
				++$bilan['ignores'];
				continue;
			}

			$def = self::definition_depuis_crm( $crm );

			// Un formulaire CRM sans champ exploitable n'écrase jamais un formulaire local existant.
			if ( empty( $def['champs'] ) ) {
				++$bilan['ignores'];
				if ( isset( $ancienne[ $slug ] ) ) {
					$nouvelle[ $slug ] = $ancienne[ $slug ];
				}
				continue;
			}

			$ref      = isset( $crm['external_ref'] ) ? (int) $crm['external_ref'] : 0;
			$local_id = 0;

			if ( $ref > 0 && IAM_Leads_Form_Builder::get( $ref ) ) {
				$local_id = $ref; // mapping explicite par external_ref.
			} elseif ( ! empty( $ancienne[ $slug ]['id'] ) && IAM_Leads_Form_Builder::get( (int) $ancienne[ $slug ]['id'] ) ) {
				$local_id = (int) $ancienne[ $slug ]['id']; // formulaire déjà créé/mappé pour ce slug.
			}

			if ( $local_id ) {
				self::mettre_a_jour_structure( $local_id, $def );
				++$bilan['synchronises'];
			} else {
				$local_id = self::creer_formulaire_local( $def );
				if ( ! $local_id ) {
					++$bilan['ignores'];
					continue;
				}
				++$bilan['crees'];
			}

			$nouvelle[ $slug ] = array(
				'id'           => $local_id,
				'external_ref' => $ref ? $ref : null,
				'version'      => isset( $crm['version'] ) ? (int) $crm['version'] : 1,
				'destination'  => ( isset( $crm['destination'] ) && 'newsletter' === $crm['destination'] ) ? 'newsletter' : 'prospects',
			);
		}

		update_option( self::OPTION_MAP, $nouvelle, false );

		return $bilan;
	}

	/**
	 * Met à jour UNIQUEMENT la structure (champs) et le nom d'un formulaire local géré. Les réglages d'envoi,
	 * la plaquette, le texte du bouton et le message de confirmation restent LOCAUX et ne sont pas touchés.
	 *
	 * @param int   $id  Identifiant du formulaire local.
	 * @param array $def Définition { nom, champs[] }.
	 */
	private static function mettre_a_jour_structure( $id, array $def ) {
		global $wpdb;

		$champs = IAM_Leads_Form_Builder::sanitize_fields( $def['champs'] );

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			IAM_Leads_Form_Builder::table(),
			array(
				'champs' => wp_json_encode( $champs ),
				'nom'    => sanitize_text_field( $def['nom'] ),
			),
			array( 'id' => (int) $id )
		);
	}

	/**
	 * Crée un formulaire local géré par le CRM, avec des réglages d'envoi par défaut (modifiables ensuite
	 * localement). Renvoie l'identifiant créé, ou 0 en cas d'échec.
	 *
	 * @param array $def Définition { nom, champs[] }.
	 * @return int
	 */
	private static function creer_formulaire_local( array $def ) {
		return (int) IAM_Leads_Form_Builder::save(
			array(
				'id'                   => 0,
				'nom'                  => $def['nom'],
				'champs'               => $def['champs'],
				'reglages'             => array(),
				'bouton_texte'         => __( 'Envoyer', 'iam-leads' ),
				'message_confirmation' => '',
				'plaquette_pdf'        => 0,
				'programme'            => '',
			)
		);
	}
}
