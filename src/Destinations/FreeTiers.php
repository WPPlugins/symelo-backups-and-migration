<?php
/**
 * Free storage the destination providers offer.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Destinations;

defined( 'ABSPATH' ) || exit;

/**
 * What each provider gives away, shown on the destination picker and the
 * settings card, so site owners can start without paying. Providers change
 * their offers: check each pricing page (the url) and update CHECKED when
 * revising this list.
 *
 * Kinds: "always" = a permanent free allowance every month, "trial" =
 * time-limited (free months, credits or a trial).
 */
final class FreeTiers {

	/**
	 * When the offers below were last checked against the providers' pages.
	 */
	const CHECKED = '2026-10-12';

	/**
	 * Offer of a destination type.
	 *
	 * @param string $type Destination type.
	 * @return array{badge: string, kind: string, text: string, url: string}|null
	 */
	public static function for_type( string $type ): ?array {
		$all = self::all();
		return $all[ $type ] ?? null;
	}

	/**
	 * Every known offer by destination type.
	 *
	 * @return array<string, array{badge: string, kind: string, text: string, url: string}>
	 */
	public static function all(): array {
		$offers = array(
			'r2'       => array(
				'badge' => __( '10 GB free', 'symelo-backups-and-migration' ),
				'kind'  => 'always',
				'text'  => __( 'Free every month: 10 GB of storage (Standard storage class), 1 million write and 10 million read requests. Downloads are never charged, so restores cost nothing.', 'symelo-backups-and-migration' ),
				'url'   => 'https://developers.cloudflare.com/r2/pricing/', // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Link to the provider's pricing page, not an offloaded asset.
			),
			'b2'       => array(
				'badge' => __( '10 GB free', 'symelo-backups-and-migration' ),
				'kind'  => 'always',
				'text'  => __( 'The first 10 GB of storage are always free. Downloads are free up to three times the amount you store each month.', 'symelo-backups-and-migration' ),
				'url'   => 'https://www.backblaze.com/cloud-storage/pricing',
			),
			'gdrive'   => array(
				'badge' => __( '15 GB free', 'symelo-backups-and-migration' ),
				'kind'  => 'always',
				'text'  => __( 'Every Google account includes 15 GB of storage at no charge, shared with Gmail and Google Photos.', 'symelo-backups-and-migration' ),
				'url'   => 'https://one.google.com/about/plans',
			),
			'onedrive' => array(
				'badge' => __( '5 GB free', 'symelo-backups-and-migration' ),
				'kind'  => 'always',
				'text'  => __( 'Every Microsoft account includes 5 GB of OneDrive storage, shared with Outlook.com attachments. Microsoft 365 plans include more.', 'symelo-backups-and-migration' ),
				'url'   => 'https://www.microsoft.com/microsoft-365/onedrive/compare-onedrive-plans',
			),
			'dropbox'  => array(
				'badge' => __( '2 GB free', 'symelo-backups-and-migration' ),
				'kind'  => 'always',
				'text'  => __( 'The free Dropbox Basic plan includes 2 GB, enough for the database and small sites.', 'symelo-backups-and-migration' ),
				'url'   => 'https://www.dropbox.com/plans',
			),
			'azure'    => array(
				'badge' => __( '5 GB free for 12 months', 'symelo-backups-and-migration' ),
				'kind'  => 'trial',
				'text'  => __( 'A new Azure free account includes 5 GB of hot blob storage (locally redundant) for 12 months, plus $200 of credit for the first 30 days.', 'symelo-backups-and-migration' ),
				'url'   => 'https://azure.microsoft.com/pricing/free-services',
			),
			's3'       => array(
				'badge' => __( 'Free trials', 'symelo-backups-and-migration' ),
				'kind'  => 'trial',
				'text'  => __( 'Amazon S3: new AWS accounts get $100 of credit (up to $200), usable for up to 6 months on the free plan; there is no permanent free storage. Wasabi: a 30-day trial with up to 1 TB, no credit card needed. Scaleway: 750 GB free for 90 days for new Object Storage users. DigitalOcean Spaces: no free tier. For storage that stays free, Cloudflare R2 and Backblaze B2 include 10 GB each.', 'symelo-backups-and-migration' ),
				'url'   => 'https://aws.amazon.com/free/',
			),
		);

		/**
		 * Free offers shown for destination types (type => badge, kind, text, url).
		 *
		 * @param array<string, array<string, string>> $offers Offers.
		 */
		return (array) apply_filters( 'symelo_backups_free_tiers', $offers );
	}
}
