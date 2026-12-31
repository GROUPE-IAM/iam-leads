<?php
/**
 * Tests unitaires HORS WordPress de la conversion « formulaire CRM → formulaire local » (étape E3).
 *
 * Ce dépôt n'embarque pas PHPUnit : ce script se lance seul et renvoie un code de sortie non nul au premier
 * échec, ce qui convient pour un contrôle manuel ou une intégration continue.
 *
 *   php tests/test-crm-sync.php
 *
 * Seules les méthodes PURES de IAM_Leads_CRM_Sync sont couvertes (elles n'appellent aucune fonction WordPress) :
 * la synchronisation en base et la résolution via get_option restent à valider en préproduction sur WordPress.
 *
 * @package IAM_Leads
 */

// La classe se protège par ABSPATH ; on la définit pour pouvoir la charger hors WordPress.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

require_once __DIR__ . '/../includes/class-crm-sync.php';

$echecs = 0;
$total  = 0;

/**
 * Affirme une égalité stricte et consigne le résultat.
 *
 * @param string $cas     Intitulé du cas.
 * @param mixed  $attendu Valeur attendue.
 * @param mixed  $obtenu  Valeur obtenue.
 */
function verifier( $cas, $attendu, $obtenu ) {
	global $echecs, $total;
	++$total;

	if ( $attendu === $obtenu ) {
		echo "  ok  : {$cas}\n";

		return;
	}

	++$echecs;
	echo "  FAIL: {$cas}\n";
	echo '        attendu : ' . var_export( $attendu, true ) . "\n";
	echo '        obtenu  : ' . var_export( $obtenu, true ) . "\n";
}

echo "== type_plugin ==\n";
verifier( 'programme → select', 'select', IAM_Leads_CRM_Sync::type_plugin( 'programme' ) );
verifier( 'telephone → tel', 'tel', IAM_Leads_CRM_Sync::type_plugin( 'telephone' ) );
verifier( 'text → text', 'text', IAM_Leads_CRM_Sync::type_plugin( 'text' ) );
verifier( 'email → email', 'email', IAM_Leads_CRM_Sync::type_plugin( 'email' ) );
verifier( 'etape → etape', 'etape', IAM_Leads_CRM_Sync::type_plugin( 'etape' ) );
verifier( 'type inconnu → text', 'text', IAM_Leads_CRM_Sync::type_plugin( 'machin' ) );
verifier( 'type non chaîne → text', 'text', IAM_Leads_CRM_Sync::type_plugin( 123 ) );

echo "== mapping_plugin ==\n";
verifier( 'programme forcé', 'programme', IAM_Leads_CRM_Sync::mapping_plugin( 'programme', null ) );
verifier( 'maps_to reconnu', 'email', IAM_Leads_CRM_Sync::mapping_plugin( 'text', 'email' ) );
verifier( 'maps_to inconnu → vide', '', IAM_Leads_CRM_Sync::mapping_plugin( 'text', 'inconnu' ) );
verifier( 'maps_to absent → vide', '', IAM_Leads_CRM_Sync::mapping_plugin( 'text', null ) );

echo "== options_plugin ==\n";
verifier( 'chaînes conservées', array( 'A', 'B' ), IAM_Leads_CRM_Sync::options_plugin( array( 'A', 'B' ) ) );
verifier(
	'{value,label} → label',
	array( 'MBA', 'DBA' ),
	IAM_Leads_CRM_Sync::options_plugin( array( array( 'value' => '5', 'label' => 'MBA' ), array( 'value' => '6', 'label' => 'DBA' ) ) )
);
verifier( 'vides écartées, trim', array( 'C' ), IAM_Leads_CRM_Sync::options_plugin( array( '', '  C  ', '   ' ) ) );
verifier( '{value} seul → value', array( 'v' ), IAM_Leads_CRM_Sync::options_plugin( array( array( 'value' => 'v' ) ) ) );

echo "== champ_depuis_crm ==\n";
$prog = IAM_Leads_CRM_Sync::champ_depuis_crm(
	array(
		'key'      => 'programme',
		'label'    => 'Programme souhaité',
		'type'     => 'programme',
		'required' => true,
		'options'  => array( array( 'value' => '5', 'label' => 'MBA Finance' ) ),
	)
);
verifier( 'programme : type select', 'select', $prog['type'] );
verifier( 'programme : mapping programme', 'programme', $prog['mapping'] );
verifier( 'programme : options = libellés', array( 'MBA Finance' ), $prog['options'] );
verifier( 'programme : requis', 1, $prog['required'] );
verifier( 'programme : name = key', 'programme', $prog['name'] );

$email = IAM_Leads_CRM_Sync::champ_depuis_crm(
	array( 'key' => 'email', 'label' => 'E-mail', 'type' => 'email', 'required' => true, 'maps_to' => 'email' )
);
verifier( 'email : type', 'email', $email['type'] );
verifier( 'email : mapping', 'email', $email['mapping'] );

$hidden = IAM_Leads_CRM_Sync::champ_depuis_crm(
	array( 'key' => 'src', 'label' => '', 'type' => 'hidden', 'value' => 'site-web' )
);
verifier( 'hidden : type', 'hidden', $hidden['type'] );
verifier( 'hidden : valeur fixe', 'site-web', $hidden['valeur'] );
verifier( 'hidden : jamais requis', 0, $hidden['required'] );

$etape = IAM_Leads_CRM_Sync::champ_depuis_crm(
	array( 'type' => 'etape', 'label' => 'Vos coordonnées', 'description' => 'Deuxième étape' )
);
verifier( 'etape : type', 'etape', $etape['type'] );
verifier( 'etape : description', 'Deuxième étape', $etape['description'] );

verifier(
	'champ sans clé ni libellé → null',
	null,
	IAM_Leads_CRM_Sync::champ_depuis_crm( array( 'type' => 'text', 'key' => '', 'label' => '' ) )
);

echo "== definition_depuis_crm ==\n";
$def = IAM_Leads_CRM_Sync::definition_depuis_crm(
	array(
		'slug'   => 'contact',
		'title'  => 'Nous contacter',
		'fields' => array(
			array( 'key' => 'email', 'label' => 'E-mail', 'type' => 'email', 'maps_to' => 'email' ),
			'ceci-n-est-pas-un-champ',
			array( 'key' => '', 'label' => '', 'type' => 'text' ),
		),
	)
);
verifier( 'definition : nom = title', 'Nous contacter', $def['nom'] );
verifier( 'definition : champs exploitables uniquement', 1, count( $def['champs'] ) );

$def_sans_titre = IAM_Leads_CRM_Sync::definition_depuis_crm(
	array( 'slug' => 'mon-slug', 'title' => '   ', 'fields' => array() )
);
verifier( 'definition : titre vide → slug', 'mon-slug', $def_sans_titre['nom'] );
verifier( 'definition : aucun champ', 0, count( $def_sans_titre['champs'] ) );

echo "== resoudre_slug_dans ==\n";
$carte = array( 'contact' => array( 'id' => 7, 'external_ref' => 42 ) );
verifier( 'slug connu + actif → id', 7, IAM_Leads_CRM_Sync::resoudre_slug_dans( $carte, 'contact', true ) );
verifier( 'slug connu + inactif → 0 (repli site)', 0, IAM_Leads_CRM_Sync::resoudre_slug_dans( $carte, 'contact', false ) );
verifier( 'slug inconnu → 0', 0, IAM_Leads_CRM_Sync::resoudre_slug_dans( $carte, 'absent', true ) );
verifier( 'carte vide → 0', 0, IAM_Leads_CRM_Sync::resoudre_slug_dans( array(), 'contact', true ) );

echo "== consentement_depuis_donnees (E4) ==\n";
$donnees_oui = array(
	array( 'label' => 'E-mail', 'valeur' => 'a@b.c', 'mapping' => 'email' ),
	array( 'label' => 'J\'accepte', 'valeur' => '1', 'mapping' => 'consentement' ),
);
$donnees_non = array(
	array( 'label' => 'J\'accepte', 'valeur' => '', 'mapping' => 'consentement' ),
);
$donnees_zero = array(
	array( 'label' => 'J\'accepte', 'valeur' => '0', 'mapping' => 'consentement' ),
);
verifier( 'consentement coché → true', true, IAM_Leads_CRM_Sync::consentement_depuis_donnees( $donnees_oui ) );
verifier( 'consentement vide → false', false, IAM_Leads_CRM_Sync::consentement_depuis_donnees( $donnees_non ) );
verifier( 'consentement « 0 » → false', false, IAM_Leads_CRM_Sync::consentement_depuis_donnees( $donnees_zero ) );
verifier( 'aucun champ consentement → false', false, IAM_Leads_CRM_Sync::consentement_depuis_donnees( array() ) );

echo "== payload_envoi (E4) ==\n";
$base = array(
	'lead_id'       => 12,
	'site'          => 'https://exemple.test',
	'form_nom'      => 'Contact',
	'nom_complet'   => 'Awa Diop',
	'email'         => 'awa@exemple.test',
	'telephone'     => '+221770000000',
	'programme'     => 'MBA Finance',
	'source'        => 'Recherche Google',
	'date_creation' => '2026-12-31 10:00:00',
);

// Formulaire non géré : payload inchangé.
$inchange = IAM_Leads_CRM_Sync::payload_envoi( $base, null, false );
verifier( 'non géré : payload identique', $base, $inchange );

// Formulaire prospect géré : ajout form_slug + consentement, reste conservé.
$prospect = IAM_Leads_CRM_Sync::payload_envoi( $base, array( 'slug' => 'contact', 'destination' => 'prospects' ), true );
verifier( 'prospect géré : form_slug ajouté', 'contact', $prospect['form_slug'] );
verifier( 'prospect géré : consentement 1', '1', $prospect['consentement'] );
verifier( 'prospect géré : téléphone conservé', '+221770000000', $prospect['telephone'] );
verifier( 'prospect géré : programme conservé', 'MBA Finance', $prospect['programme'] );

// Formulaire newsletter : seulement identité minimale + consentement, AUCUNE donnée de qualification.
$news = IAM_Leads_CRM_Sync::payload_envoi( $base, array( 'slug' => 'infolettre', 'destination' => 'newsletter' ), true );
verifier(
	'newsletter : clés limitées',
	array( 'lead_id', 'form_slug', 'nom_complet', 'email', 'consentement', 'date_creation' ),
	array_keys( $news )
);
verifier( 'newsletter : form_slug', 'infolettre', $news['form_slug'] );
verifier( 'newsletter : email', 'awa@exemple.test', $news['email'] );
verifier( 'newsletter : nom complet', 'Awa Diop', $news['nom_complet'] );
verifier( 'newsletter : consentement 1', '1', $news['consentement'] );
verifier( 'newsletter : PAS de téléphone', false, array_key_exists( 'telephone', $news ) );
verifier( 'newsletter : PAS de programme', false, array_key_exists( 'programme', $news ) );
verifier( 'newsletter : PAS de source', false, array_key_exists( 'source', $news ) );

// Newsletter sans consentement : champ vide (le CRM renverra 422 « consentement requis »).
$news_sans = IAM_Leads_CRM_Sync::payload_envoi( $base, array( 'slug' => 'infolettre', 'destination' => 'newsletter' ), false );
verifier( 'newsletter sans consentement → vide', '', $news_sans['consentement'] );

echo "\n";
if ( $echecs > 0 ) {
	echo "ÉCHEC : {$echecs} test(s) en échec sur {$total}.\n";
	exit( 1 );
}

echo "OK : {$total} tests passés.\n";
exit( 0 );
