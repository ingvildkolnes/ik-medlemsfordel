<?php
defined( 'ABSPATH' ) || exit;

define( 'IK_MF_GITHUB_REPO', 'ingvildkolnes/ik-medlemsfordel' );
define( 'IK_MF_SLUG',        'ik-medlemsfordel' );
define( 'IK_MF_FILE',        'ik-medlemsfordel/ik-medlemsfordel.php' );

add_filter( 'update_plugins_github.com', 'ik_mf_check_update', 10, 4 );

function ik_mf_check_update( $update, $plugin_data, $plugin_file, $locales ) {
    if ( IK_MF_FILE !== $plugin_file ) return $update;

    $response = wp_remote_get(
        'https://api.github.com/repos/' . IK_MF_GITHUB_REPO . '/releases/latest',
        array(
            'headers' => array(
                'Accept'     => 'application/vnd.github.v3+json',
                'User-Agent' => 'WordPress/' . get_bloginfo( 'version' ),
            ),
            'timeout' => 10,
        )
    );

    if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
        return $update;
    }

    $release = json_decode( wp_remote_retrieve_body( $response ), true );
    if ( empty( $release['tag_name'] ) ) return $update;

    $latest_version = ltrim( $release['tag_name'], 'v' );

    $package_url = '';
    foreach ( $release['assets'] ?? array() as $asset ) {
        if ( substr( $asset['name'], -4 ) === '.zip' ) {
            $package_url = $asset['browser_download_url'];
            break;
        }
    }

    if ( empty( $package_url ) ) return $update;
    if ( ! version_compare( $latest_version, $plugin_data['Version'], '>' ) ) return $update;

    return array(
        'id'           => 'github.com/' . IK_MF_GITHUB_REPO,
        'slug'         => IK_MF_SLUG,
        'version'      => $latest_version,
        'url'          => 'https://github.com/' . IK_MF_GITHUB_REPO,
        'package'      => $package_url,
        'requires_php' => '7.4',
    );
}
