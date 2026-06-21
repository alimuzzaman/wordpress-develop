<?php

/**
 * Tests that unzip_file() normalizes redundant current-directory ("./")
 * segments in ZIP entry paths.
 *
 * Such entries (for example "./style.css" or "theme/./style.css") are produced
 * by some archive tools. The Direct filesystem method relies on the operating
 * system to resolve the redundant segments, but remote methods such as FTP and
 * SSH operate on the path literally, which previously caused unzip_file() to
 * create directories and copy files to the wrong location and fail with a
 * "Could not create directory." error.
 *
 * The extraction tests run on the Direct method and inspect the list of
 * directories core computed (via the "pre_unzip_file" filter). The redundant
 * segments are present in that list before the operating system resolves them,
 * so the assertions catch the bug without requiring a remote filesystem.
 *
 * @group file
 * @group filesystem
 * @group upgrade
 *
 * @covers ::_unzip_file_remove_dot_segments
 * @covers ::_unzip_file_ziparchive
 * @covers ::_unzip_file_pclzip
 */
class Tests_Filesystem_UnzipFileDotSegments extends WP_UnitTestCase {

	/**
	 * Full path to a temporary ZIP file created for a test.
	 *
	 * @var string
	 */
	private $zip_file = '';

	/**
	 * The destination directory used for an extraction test.
	 *
	 * @var string
	 */
	private $dest_dir = '';

	/**
	 * The list of directories core computed during extraction.
	 *
	 * @var string[]
	 */
	private $captured_needed_dirs = array();

	public static function set_up_before_class() {
		parent::set_up_before_class();

		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();
	}

	public function tear_down() {
		if ( '' !== $this->zip_file && file_exists( $this->zip_file ) ) {
			unlink( $this->zip_file );
		}

		if ( '' !== $this->dest_dir && is_dir( $this->dest_dir ) ) {
			$this->rmdir( $this->dest_dir );
			$this->delete_folders( $this->dest_dir );
		}

		parent::tear_down();
	}

	/**
	 * Tests that _unzip_file_remove_dot_segments() strips current-directory
	 * segments while leaving everything else (including parent segments) intact.
	 *
	 * @ticket 12345
	 *
	 * @dataProvider data_remove_dot_segments
	 *
	 * @param string $name     The ZIP entry path.
	 * @param string $expected The expected normalized path.
	 */
	public function test_remove_dot_segments( $name, $expected ) {
		$this->assertSame( $expected, _unzip_file_remove_dot_segments( $name ) );
	}

	/**
	 * Data provider.
	 *
	 * @return array[]
	 */
	public function data_remove_dot_segments() {
		return array(
			'no dot segment'            => array( 'style.css', 'style.css' ),
			'nested, no dot segment'    => array( 'theme/style.css', 'theme/style.css' ),
			'directory, no dot segment' => array( 'theme/', 'theme/' ),
			'leading dot, file'         => array( './style.css', 'style.css' ),
			'leading dot, nested file'  => array( './theme/style.css', 'theme/style.css' ),
			'leading dot, directory'    => array( './theme/', 'theme/' ),
			'embedded dot segment'      => array( 'theme/./style.css', 'theme/style.css' ),
			'multiple dot segments'     => array( './theme/./assets/./app.js', 'theme/assets/app.js' ),
			'trailing dot segment'      => array( 'theme/.', 'theme/' ),
			'root dot only'             => array( '.', '' ),
			'root dot slash only'       => array( './', '' ),
			// Parent segments must be preserved so validate_file() can reject them.
			'parent segment untouched'  => array( '../style.css', '../style.css' ),
			'dot then parent'           => array( './../style.css', '../style.css' ),
		);
	}

	/**
	 * Tests that _unzip_file_ziparchive() does not target paths containing a
	 * "." segment when extracting "./"-prefixed entries.
	 *
	 * @ticket 12345
	 */
	public function test_ziparchive_does_not_target_dot_segment_paths() {
		if ( ! class_exists( 'ZipArchive' ) ) {
			$this->markTestSkipped( 'This test requires the ZipArchive class.' );
		}

		$this->assert_extracts_without_dot_segments( '_unzip_file_ziparchive' );
	}

	/**
	 * Tests that _unzip_file_pclzip() does not target paths containing a
	 * "." segment when extracting "./"-prefixed entries.
	 *
	 * @ticket 12345
	 */
	public function test_pclzip_does_not_target_dot_segment_paths() {
		if ( ! class_exists( 'ZipArchive' ) ) {
			$this->markTestSkipped( 'A ZIP file is created with the ZipArchive class for this test.' );
		}

		$this->assert_extracts_without_dot_segments( '_unzip_file_pclzip' );
	}

	/**
	 * Builds a "./"-prefixed ZIP, extracts it with the given function, and
	 * asserts no directory targeted for creation contains a "." segment and
	 * that the contents land at their normalized paths.
	 *
	 * @param callable $unzip_function Either _unzip_file_ziparchive or _unzip_file_pclzip.
	 */
	private function assert_extracts_without_dot_segments( $unzip_function ) {
		$this->zip_file = $this->create_dot_segment_zip();
		$this->dest_dir = trailingslashit( wp_tempnam( 'unzip-dot-segments' ) . '-dir' );
		mkdir( $this->dest_dir );

		$this->captured_needed_dirs = array();
		add_filter( 'pre_unzip_file', array( $this, 'capture_needed_dirs' ), 10, 4 );
		$result = call_user_func( $unzip_function, $this->zip_file, $this->dest_dir );
		remove_filter( 'pre_unzip_file', array( $this, 'capture_needed_dirs' ), 10 );

		$this->assertTrue( $result, 'The archive should extract without error.' );

		// None of the directories core decided to create should contain a "." segment.
		foreach ( $this->captured_needed_dirs as $dir ) {
			$this->assertStringNotContainsString( '/./', $dir . '/', "Directory '$dir' should not contain a '.' segment." );
		}

		// The contents should land at their normalized locations.
		$this->assertFileExists( $this->dest_dir . 'manifest.json' );
		$this->assertDirectoryExists( $this->dest_dir . 'images' );
		$this->assertFileExists( $this->dest_dir . 'images/logo.png' );
	}

	/**
	 * Tests that normalization does not open a directory traversal hole: an
	 * entry that resolves above the destination must still be rejected by
	 * validate_file() and must not be written outside the destination.
	 *
	 * @ticket 12345
	 *
	 * @dataProvider data_unzip_functions
	 *
	 * @param string $unzip_function Either _unzip_file_ziparchive or _unzip_file_pclzip.
	 */
	public function test_does_not_extract_outside_destination( $unzip_function ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			$this->markTestSkipped( 'This test requires the ZipArchive class.' );
		}

		$this->zip_file = wp_tempnam( 'traversal.zip' );

		$zip = new ZipArchive();
		$zip->open( $this->zip_file, ZipArchive::OVERWRITE );
		// "./" in front of a parent reference must not bypass the traversal guard.
		$zip->addFromString( './../escaped.txt', 'escaped' );
		$zip->addFromString( './safe.txt', 'safe' );
		$zip->close();

		$this->dest_dir = trailingslashit( wp_tempnam( 'unzip-traversal' ) . '-dir' );
		mkdir( $this->dest_dir );

		$escaped = dirname( untrailingslashit( $this->dest_dir ) ) . '/escaped.txt';
		// Guard against a pre-existing file from an earlier run.
		if ( file_exists( $escaped ) ) {
			unlink( $escaped );
		}

		$result = call_user_func( $unzip_function, $this->zip_file, $this->dest_dir );

		// The traversing entry must not be written outside the destination.
		$this->assertFileDoesNotExist( $escaped, 'A "../" entry must not escape the destination.' );

		if ( file_exists( $escaped ) ) {
			unlink( $escaped );
		}

		// The well-formed entry should still extract.
		$this->assertTrue( $result, 'The archive should extract without error.' );
		$this->assertFileExists( $this->dest_dir . 'safe.txt' );
	}

	/**
	 * Data provider supplying both unzip implementations.
	 *
	 * @return array[]
	 */
	public function data_unzip_functions() {
		return array(
			'ZipArchive' => array( '_unzip_file_ziparchive' ),
			'PclZip'     => array( '_unzip_file_pclzip' ),
		);
	}

	/**
	 * Captures the list of directories core computed during extraction.
	 *
	 * @param mixed    $pre         The pre_unzip_file short-circuit value.
	 * @param string   $file        The ZIP file path.
	 * @param string   $to          The destination.
	 * @param string[] $needed_dirs The directories core will create.
	 * @return mixed The unchanged $pre value so extraction proceeds.
	 */
	public function capture_needed_dirs( $pre, $file, $to, $needed_dirs ) {
		$this->captured_needed_dirs = $needed_dirs;
		return $pre;
	}

	/**
	 * Creates a ZIP file whose entries all carry a leading "./", including an
	 * explicit "./" root directory entry.
	 *
	 * @return string Full path to the created ZIP file.
	 */
	private function create_dot_segment_zip() {
		$zip_file = wp_tempnam( 'dot-segments.zip' );

		$zip = new ZipArchive();
		$zip->open( $zip_file, ZipArchive::OVERWRITE );
		$zip->addEmptyDir( './' );
		$zip->addEmptyDir( './images' );
		$zip->addFromString( './manifest.json', '{"ok":true}' );
		$zip->addFromString( './images/logo.png', 'PNG' );
		$zip->close();

		return $zip_file;
	}
}
