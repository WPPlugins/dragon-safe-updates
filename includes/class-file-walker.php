<?php
/**
 * Batched directory walk.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * File_Walker class.
 *
 * Lists a directory tree a few directories at a time, carrying its position in a
 * plain array so a job can put it in a cursor and resume. Deliberately free of
 * WordPress dependencies so the traversal and the exclusion rules can be tested
 * directly.
 *
 * Shared rather than reimplemented: the archive and the file sync must agree on
 * what is inside a site, in particular on skipping the migration directory. A
 * second walker that forgot that would put every previous dump and backup inside
 * the thing it was building.
 */
class File_Walker {

	/**
	 * Absolute path of the tree being walked.
	 *
	 * @var string
	 */
	private string $root;

	/**
	 * Absolute paths that must not be descended into.
	 *
	 * @var array<string>
	 */
	private array $exclude;

	/**
	 * Constructor.
	 *
	 * @param string        $root    Directory to walk.
	 * @param array<string> $exclude Absolute paths to skip.
	 */
	public function __construct( string $root, array $exclude = array() ) {
		$this->root = rtrim( $root, '/\\' );

		$this->exclude = array_values(
			array_map(
				static fn ( string $path ): string => rtrim( $path, '/\\' ),
				$exclude
			)
		);
	}

	/**
	 * Build the starting state.
	 *
	 * @return array
	 */
	public function start(): array {
		return array( 'pending' => array( '' ) );
	}

	/**
	 * Whether the walk has nothing left to visit.
	 *
	 * @param array $state Walk state.
	 * @return bool
	 */
	public function is_finished( array $state ): bool {
		return empty( $state['pending'] );
	}

	/**
	 * Visit up to a few directories.
	 *
	 * @param array $state     Walk state.
	 * @param int   $per_tick  Directories to list this call.
	 * @return array{state:array,files:array<array{path:string,size:int,mtime:int}>,symlinks:int,links:array<int,array{path:string,target:string}>,unreadable:array<int,string>}
	 */
	public function step( array $state, int $per_tick = 40 ): array {
		$files      = array();
		$listed     = 0;
		$symlinks   = 0;
		$links      = array();
		$unreadable = array();

		while ( $listed < $per_tick && ! empty( $state['pending'] ) ) {
			$relative = (string) array_shift( $state['pending'] );
			++$listed;

			$directory = '' === $relative ? $this->root : $this->root . '/' . $relative;

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_opendir -- Reported to the caller (see below) rather than throwing out of a batched walk.
			$handle = @opendir( $directory );

			if ( false === $handle ) {
				// REPORTED, not silently skipped. Everything under a
				// directory that will not open is missing from the walk, and
				// a snapshot built from that walk looks whole while it is
				// not - restoring it replaces the package directory and
				// deletes exactly the files the walk never saw. Callers that
				// only want a byte count can ignore this; `Zipper` cannot.
				$unreadable[] = '' === $relative ? '.' : $relative;

				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readdir, Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Idiomatic readdir loop, compared against false explicitly.
			while ( false !== ( $name = readdir( $handle ) ) ) {
				if ( '.' === $name || '..' === $name ) {
					continue;
				}

				$child = '' === $relative ? $name : $relative . '/' . $name;
				$full  = $directory . '/' . $name;

				if ( $this->is_excluded( $full ) ) {
					continue;
				}

				/*
				 * No symlink of any kind is followed. A directory link pointing back
				 * up the tree would make the walk run forever; a link of either kind
				 * pointing outside it would quietly pull files from elsewhere on the
				 * server - /etc/passwd in an archive is how that story ends. They are
				 * counted so the omission is reported, not silent.
				 */
				if ( is_link( $full ) ) {
					++$symlinks;

					// The link itself is recorded - its relative path and the
					// raw target it was written with - so a restore can put
					// it back exactly as it was without the walk ever having
					// followed it.
					$target = $this->link_target( $full );

					if ( is_string( $target ) && '' !== $target ) {
						$links[] = array(
							'path'   => $child,
							'target' => $target,
						);

						continue;
					}

					// A link whose target cannot be read is REPORTED, not
					// dropped. Dropping it left a snapshot that looked whole
					// with a link missing from it - and restoring one
					// replaces the whole package directory, so the link
					// would have been deleted for good by the rollback meant
					// to save it. Same answer as an unreadable directory.
					$unreadable[] = $child;

					continue;
				}

				if ( is_dir( $full ) ) {
					$state['pending'][] = $child;
					continue;
				}

				if ( ! is_file( $full ) ) {
					continue;
				}

				$files[] = array(
					'path'  => $child,
					'size'  => (int) filesize( $full ),
					'mtime' => (int) filemtime( $full ),
				);
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_closedir -- See note above.
			closedir( $handle );
		}

		return array(
			'state'      => $state,
			'files'      => $files,
			'symlinks'   => $symlinks,
			'links'      => $links,
			'unreadable' => $unreadable,
		);
	}

	/**
	 * The raw target a symlink was written with, or false when it cannot be
	 * read.
	 *
	 * Its own method so the unreadable case can be exercised: a dangling or
	 * permission-denied link cannot be produced on demand on every
	 * platform, and the branch that reports it is the one that keeps a
	 * half-captured snapshot from being called whole.
	 *
	 * @param string $path Absolute path of the link.
	 * @return string|false
	 */
	protected function link_target( string $path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Reading the link's own target, not following it; WP_Filesystem has no equivalent, and a link that cannot be read is reported by the caller.
		return @readlink( $path );
	}

	/**
	 * Whether a path is one of the excluded trees.
	 *
	 * @param string $path Absolute path.
	 * @return bool
	 */
	private function is_excluded( string $path ): bool {
		$path = rtrim( $path, '/\\' );

		foreach ( $this->exclude as $excluded ) {
			// Compared as a whole path segment. A plain prefix test would also skip
			// a sibling whose name merely starts the same, such as uploads-old
			// alongside uploads.
			if ( $path === $excluded || str_starts_with( $path, $excluded . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The absolute path a relative entry refers to.
	 *
	 * @param string $relative Relative path from the walk.
	 * @return string
	 */
	public function absolute( string $relative ): string {
		return $this->root . '/' . ltrim( $relative, '/\\' );
	}
}
