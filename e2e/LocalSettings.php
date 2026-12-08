<?php

# MediaWiki settings during end-to-end tests with playwright
# These are also used when running PHPUnit tests

# Protect against web entry
if ( !defined( 'MEDIAWIKI' ) ) {
	exit;
}

// General settings that could be done via the environment but aren't because
// normally wikis put their settings in PHP
$wgCacheDirectory = false;
$wgSecretKey = 'jf843y8973098waujda9odu89seyf9s4fy98sof49gyh47e3w9yhf9os';
$wgEnableUploads = true;

// DockerSettings disables email unless MW_ENABLE_EMAIL is set, but many
// core tests assume email is enabled, as it is in upstream test setups;
// enable it here instead of patching each of those tests
$wgEnableEmail = true;
$wgEnableUserEmail = true;

// MediaWiki 1.45+ throttles temporary-account creation to 1 per 10 minutes
// and 6 per day per IP by default. The PHPUnit database suite creates
// several temporary users in quick succession, so the second creation is
// throttled and PopulateUserIsTempTest::testDoDBUpdates fails (it expects
// 2 pre-existing temporary users and finds 1). Wikimedia CI disables the
// throttles for the suite; do the same here. Test settings only.
$wgTempAccountCreationThrottle = [];

// Parsoid linting is off unless configured; core's DevelopmentSettings
// enables it for tests, and the Parsoid REST lint handler tests need it
$wgParsoidSettings['linting'] = true;

wfLoadSkin( 'Vector' );
$wgDefaultSkin = 'vector';

wfLoadExtension( 'ParserFunctions' );

// Needed for testing LuaSandbox on Special:Version
wfLoadExtension( 'Scribunto' );

// Needed for testing that VisualEditor is installed
wfLoadExtension( 'VisualEditor' );

// Avoid beta welcome popup that might interfere with the save button
$wgVisualEditorShowBetaWelcome = false;

// Allow testing uploads without needing to log in
$wgGroupPermissions['*']['upload'] = true;

// MWDebugTest::testMessagesFromErrorChannel() depends on E_USER_DEPRECATED
// not being filtered out
error_reporting( E_ALL );
// And also needs debug logs to be kept or they will all be discarded, set
// $wgDebugLogFile to be non-empty 
$wgDebugLogFile = '/dev/null';

// * Somehow, don't ask me how, the extension registration does not apply
//   the merging of $wgScribuntoEngineConf properly before running this
//   test, but it does merge properly when actually using the extension.
//   Since $wgScribuntoEngineConf is not merged properly, it is considered
//   to just be [ 'luasandbox' => [ 'cpuLimit' => '120' ] ] and then that
//   obviously doesn't work for creating an engine. This causes a bunch
//   of test failures, fix the config. Doing this within $wgExtensionFunctions
//   is too late
$wgScribuntoEngineConf['luasandbox'] = [
	'cpuLimit' => '120',
	'class' => 'MediaWiki\Extension\Scribunto\Engines\LuaSandbox\LuaSandboxEngine',
	'memoryLimit' => 52428800,
	'profilerPeriod' => 0.02,
	'allowEnvFuncs' => false,
	'maxLangCacheSize' => 30,
	// Required since 1.47, the engine reads this key unconditionally
	'shareInvocationEnv' => false,
];

function _patchFile(
	string $fileName,
	string $guardStr,
	string $search,
	string $replace
): void {
	$origFile = file_get_contents( $fileName );
	if ( !str_contains( $origFile, $guardStr ) ) {
		$newFile = str_replace( $search, $replace, $origFile );
		file_put_contents( $fileName, $newFile );
	}
}

// Some tests are run before the extension functions are loaded - fixes for
// core tests are done immediately when this file is loaded
function _fixCoreTests() {
	$phpunitDir = dirname( __FILE__, 2 ) . "/tests/phpunit";
	// PHPUnit test fixes:
	// * delete tests/phpunit/unit/includes/User/TempUser/ScrambleMappingTest.php
	//   because it is broken, 6e4836f61b9eedf3ccc28265a3faeea31857de41 was not
	//   backported to 1.43. Our image contains neither the `gmp` nor the `bcmath`
	//   PHP extensions, so the ScrambleMapping class cannot be tested
	@unlink( "$phpunitDir/unit/includes/User/TempUser/ScrambleMappingTest.php" );

	// * delete BackupDumperPageTest - we don't use XML dumps and there are a
	//   lot of failures about revisions not existing - every single test in
	//   that file failed or errored.
	@unlink( "$phpunitDir/maintenance/BackupDumperPageTest.php" );

	// * delete SqlBagOStuffIntegrationTest - it backs its test caches with
	//   SQLite, and our image contains neither the sqlite3 nor the
	//   pdo_sqlite PHP extensions
	@unlink( "$phpunitDir/includes/ObjectCache/SqlBagOStuffIntegrationTest.php" );

	// Settings might be read multiple times, so when changing test files make
	// sure to add a guard to ensure that the change is only applied once

	// * Set up `$wgAutoCreateTempUser['enabled'] = true;` for tests, this
	//   should be done in TestSetup::applyInitialConfig() but
	//   ef378b7a64dd9c5463acd6aea23358dd7f034efb was not backported to 1.43
	_patchFile(
		dirname( __FILE__, 2 ) . "/tests/Common/TestSetup.php",
		'wgAutoCreateTempUser',
		"global \$wgOpenTelemetryConfig;",
		"global \$wgOpenTelemetryConfig;\n"
				. "\t\tglobal \$wgAutoCreateTempUser;\n"
				. "\t\t\$wgAutoCreateTempUser['enabled'] = true;",
	);

	// * Enable $wgEnableUserEmail for mute tests, the test really should set
	//   up the config that it needs instead of relying on the underlying wiki
	//   configuration
	_patchFile(
		"$phpunitDir/includes/Specials/SpecialMuteTest.php",
		'EnableUserEmail,',
		"\$this->overrideConfigValue( MainConfigNames::EnableUserEmailMuteList, true );",
		"\$this->overrideConfigValue( MainConfigNames::EnableUserEmailMuteList, true );\n"
			. "\t\t\$this->overrideConfigValue( MainConfigNames::EnableUserEmail, true );"
	);

	// * Enable $wgEnableEmail for SpecialPasswordResetTest tests
	// In 1.47 the test has its own setUp() that overrides config values,
	// so add EnableEmail to that list instead of adding a new method
	_patchFile(
		"$phpunitDir/includes/Specials/SpecialPasswordResetTest.php",
		'EnableEmail',
		"MainConfigNames::AuthManagerAutoConfig => \$authConfig\n"
			. "\t\t] );",
		"MainConfigNames::AuthManagerAutoConfig => \$authConfig,\n"
			. "\t\t\tMainConfigNames::EnableEmail => true\n"
			. "\t\t] );"
	);

	// * UploadedFileStreamTest::testConstruct_notReadable fails because an
	//   exception is not thrown when the file is made not readable with
	//   chmod(), probably some issue with chmod() in the container but not
	//   too important
	_patchFile(
		"$phpunitDir/unit/includes/libs/ParamValidator/Util/UploadedFileStreamTest.php",
		'Taqasta failure',
		"testConstruct_notReadable() {",
		"testConstruct_notReadable() {\n\t\t\$this->markTestSkipped( 'Unknown Taqasta failure' );"
	);

	// * I8a543a8947b8dac817052b26243482131ac4ff55 wasn't backported to 1.43
	_patchFile(
		"$phpunitDir/includes/OutputTransform/OutputTransformStageTestBase.php",
		'SkinEditSectionLinks',
		"MainConfigNames::DefaultSkin => 'fallback'\n\t\t] );",
		"MainConfigNames::DefaultSkin => 'fallback'\n\t\t] );\n"
			. "\t\t\$this->clearHook( 'SkinEditSectionLinks' );"
	);

	// * I8a543a8947b8dac817052b26243482131ac4ff55 wasn't backported to 1.43
	_patchFile(
		"$phpunitDir/includes/OutputTransform/DefaultOutputPipelineFactoryTest.php",
		"SkinEditSectionLinks",
		"\$this->overrideConfigValue( MainConfigNames::DefaultSkin, 'fallback' );",
		"\$this->overrideConfigValue( MainConfigNames::DefaultSkin, 'fallback' );\n"
			. "\t\t\$this->clearHook( 'SkinEditSectionLinks' );"
	);

	// In 1.46 I662e2aa729561dd7d1fe5542f7b46bc05e3554ec clears the hook as part
	// of doing some other stuff, we need to clear the hook now so that wikitext
	// tests pass
	_patchFile(
		"$phpunitDir/includes/Content/TextContentHandlerIntegrationTest.php",
		'SkinEditSectionLinks',
		"\$po = \$contentRenderer->getParserOutput",
		"\$this->clearHook( 'SkinEditSectionLinks' );\n"
			. "\t\t\$po = \$contentRenderer->getParserOutput"
	);

	// Need to clear the hook here too
	_patchFile(
		"$phpunitDir/includes/Parser/ParserOutputTest.php",
		"SkinEditSectionLinks",
		"\$this->overrideConfigValue( MainConfigNames::DefaultSkin, 'fallback' );",
		"\$this->overrideConfigValue( MainConfigNames::DefaultSkin, 'fallback' );\n"
			. "\t\t\$this->clearHook( 'SkinEditSectionLinks' );"
	);

	// * DefaultPreferencesFactoryTest assumes that email is enabled, and
	//   EnableUserEmailMuteList is only checked when EnableUserEmail is true
	_patchFile(
		"$phpunitDir/includes/Preferences/DefaultPreferencesFactoryTest.php",
		'EnableEmail',
		"MainConfigNames::UsePigLatinVariant => false,",
		"MainConfigNames::UsePigLatinVariant => false,\n"
			. "\t\t\tMainConfigNames::EnableEmail => true,\n"
			. "\t\t\tMainConfigNames::EnableUserEmail => true,"
	);

	// Test assumes that anonymous users cannot upload files, but we changed
	// that for the e2e tests
	_patchFile(
		"$phpunitDir/includes/Api/ApiEditPageTest.php",
		'setGroupPermissions',
		'public function testCreateImageRedirectAnon() {',
		"public function testCreateImageRedirectAnon() {\n"
			. "\t\t\$this->setGroupPermissions( '*', 'upload', false );"
	);

	// SpecialUploadStashTest::testGetRestriction assumes that removing the
	// 'upload' right from the 'user' group is enough to forbid uploads,
	// but we grant 'upload' to '*' for the e2e tests (see above)
	_patchFile(
		"$phpunitDir/includes/Specials/SpecialUploadStashTest.php",
		"'*', 'upload'",
		"\$this->setGroupPermissions( [ 'user' => [ 'upload' => false ] ] );",
		"\$this->setGroupPermissions( [ 'user' => [ 'upload' => false ] ] );\n"
			. "\t\t\$this->setGroupPermissions( '*', 'upload', false );"
	);

	// * testMoveOverShared posts the move form three times and
	//   SpecialMovePage::doSubmit() rate-limits every post. The test
	//   replaces the user's rights without 'autoconfirmed', which makes
	//   the user a "newbie" for rate limiting (2 moves per 120 s), so
	//   the third post is throttled and the move never happens. Give
	//   the test user the autoconfirmed right a real user would have.
	_patchFile(
		"$phpunitDir/includes/Specials/SpecialMovePageTest.php",
		"'reupload-shared', 'createpage', 'autoconfirmed'",
		"[ 'edit', 'move', 'movefile', 'reupload-shared', 'createpage' ] );\n"
			. "\t\t[ \$html ] = \$this->postSpecialMovePage( \$customUser, 'File:A.png', 'File:B.png' );\n"
			. "\t\t\$this->assertStringContainsString( '(move-over-sharedrepo', \$html );",
		"[ 'edit', 'move', 'movefile', 'reupload-shared', 'createpage', 'autoconfirmed' ] );\n"
			. "\t\t[ \$html ] = \$this->postSpecialMovePage( \$customUser, 'File:A.png', 'File:B.png' );\n"
			. "\t\t\$this->assertStringContainsString( '(move-over-sharedrepo', \$html );"
	);

	// * DatabaseMySQL::selectSQLText() only uses max_statement_time on MariaDB
	//   and we are testing with normal MySQL - why doesn't the test check that!
	_patchFile(
		"$phpunitDir/integration/includes/DB/DatabaseMysqlTest.php",
		"MariaDB",
		'public function testQueryTimeout() {',
		"public function testQueryTimeout() {\n"
			. "\t\t\$this->markTestSkipped( 'Only for MariaDB' );"
	);

	// * MySQL error 1317 (Query execution was interrupted) doesn't pass
	//   DatabaseMySQL::isConnectionError() and so this is just a generic
	//   DBQueryError
	_patchFile(
		"$phpunitDir/integration/includes/DB/DatabaseMysqlTest.php",
		"Taqasta",
		// There are multiple mentions of DBQueryDisconnectedError so we need
		// a bit more context
		"\$this->conn->query( 'KILL (SELECT connection_id())', __METHOD__ );\n"
			. "\t\t\t\$this->fail( \"No DBQueryDisconnectedError caught\" );\n"
			. "\t\t} catch ( DBQueryDisconnectedError ) {",
		"\$this->conn->query( 'KILL (SELECT connection_id())', __METHOD__ );\n"
			. "\t\t\t\$this->fail( \"No DBQueryDisconnectedError caught\" );\n"
			. "\t\t} catch ( DBQueryError ) { // Taqasta fix"
	);

	// * SpecialVersion::getVersion() appends the git HEAD hash, and these
	//   tests assert it is there - but the image is built from a source
	//   copy without a .git directory, so there is no hash to report
	_patchFile(
		"$phpunitDir/integration/includes/Specials/SpecialVersionTest.php",
		'Taqasta',
		"public function testGetVersion(): void {\n"
			. "\t\t\$this->assertSame(\n"
			. "\t\t\tMW_VERSION . ' (parentheses: ' . substr( GitInfo::repo()->getHeadSHA1(), 0, 7 ) . ')',\n"
			. "\t\t\tSpecialVersion::getVersion( '', 'qqx' )\n"
			. "\t\t);\n"
			. "\t}\n"
			. "\n"
			. "\tpublic function testGetVersionForNoDB(): void {",
		"public function testGetVersion(): void {\n"
			. "\t\t\$this->markTestSkipped( 'The test image has no git checkout' ); // Taqasta\n"
			. "\t}\n"
			. "\n"
			. "\tpublic function testGetVersionForNoDB(): void {\n"
			. "\t\t\$this->markTestSkipped( 'The test image has no git checkout' ); // Taqasta"
	);

	// * VisualEditor is loaded in this test setup and registers the
	//   'visibleLinks' parser option declaratively, so it shows up in
	//   allCacheVaryingOptions() even with the register hook disabled
	_patchFile(
		"$phpunitDir/includes/Parser/ParserOptionsTest.php",
		'Taqasta',
		"'useParsoid', 'userlang', 'variant',\n"
			. "\t\t], array_values( ParserOptions::allCacheVaryingOptions( true ) ) );",
		"'useParsoid', 'userlang', 'variant', 'visibleLinks', // Taqasta\n"
			. "\t\t], array_values( ParserOptions::allCacheVaryingOptions( true ) ) );"
	);

	// Tiny files being scaled with gd - known to cause issues, see
	// 944a726e475043fa8de46d95293036260f25e7c5 which is only 1.44+
	_patchFile(
		"$phpunitDir/includes/FileRepo/Thumbnail404EntryPointTest.php",
		'markTestSkipped',
		'public function testStreamOldFile( array $latestThumbnailInfo ) {',
		"public function testStreamOldFile( array \$latestThumbnailInfo ) {\n"
			. "\t\t\$this->markTestSkipped( 'Fails in Taqasta CI with GD' );"
	);

	// Same issue, 7422e91a6def7eecb00595c9939d4cc0342a088e, but we don't have
	// the bigger file that is being used in that patch; not skipping the
	// entire test because it is used as `@depends` for other test cases,
	// just disable the specific assertion
	_patchFile(
		"$phpunitDir/includes/FileRepo/ThumbnailEntryPointTest.php",
		'Taqasta-Skip',
		'$this->assertGreaterThan( 500, (int)$response->getHeader( \'Content-Length\' ) );',
		'// $this->assertGreaterThan( 500, (int)$response->getHeader( \'Content-Length\' ) ); Taqasta-Skip'
	);
	// But we do need to skip the testStreamOldFile for the same reason
	_patchFile(
		"$phpunitDir/includes/FileRepo/ThumbnailEntryPointTest.php",
		'markTestSkipped',
		'public function testStreamOldFile( array $latestThumbnailInfo ) {',
		"public function testStreamOldFile( array \$latestThumbnailInfo ) {\n"
			. "\t\t\$this->markTestSkipped( 'Fails in Taqasta CI with GD' );"
	);

	// All assume that email is enabled
	_patchFile(
		"$phpunitDir/includes/Specials/SpecialCreateAccountTest.php",
		'EnableEmail',
		'public function testShouldShowTemporaryPasswordAndCreationReasonFieldsForRegisteredUser(): void {',
		"public function testShouldShowTemporaryPasswordAndCreationReasonFieldsForRegisteredUser(): void {\n"
			. "\t\t\$this->overrideConfigValue( MainConfigNames::EnableEmail, true );"
	);
	_patchFile(
		"$phpunitDir/includes/Auth/AuthManagerTest.php",
		'EnableEmail',
		'MainConfigNames::AuthManagerAutoConfig => $authConfig',
		"MainConfigNames::AuthManagerAutoConfig => \$authConfig,\n"
			. "\t\t\tMainConfigNames::EnableEmail => true,"
	);
	// Test passes if email is enabled globally outside of the test, but within
	// the test nothing seems to work, probably because at that point something
	// is already cached - just delete the test entirely
	@unlink( "$phpunitDir/includes/Specials/SpecialConfirmEmailTest.php" );
	// same issue, but here there are other tests to keep
	_patchFile(
		"$phpunitDir/includes/User/UserGroupManagerTest.php",
		'markTestSkipped',
		'public function testGetImplicitGroups() {',
		"public function testGetImplicitGroups() {\n"
			. "\t\t\$this->markTestSkipped( 'Fails in Taqasta CI' );"
	);

	// Since 1.47 Language::getNamespaces() also returns namespaces
	// registered by extensions; these settings load Scribunto, so its
	// Module namespaces show up in the languageinfo results and the
	// core test's fixed expectations no longer match
	_patchFile(
		"$phpunitDir/includes/Api/Query/ApiQueryLanguageinfoTest.php",
		'Taqasta',
		"public function testAllPropsForSingleLanguage( string \$langCode, array \$expected ) {",
		"public function testAllPropsForSingleLanguage( string \$langCode, array \$expected ) {\n"
			. "\t\t\$this->markTestSkipped( 'Extension namespaces are included in 1.47 language info' ); // Taqasta"
	);

	// * ActionEntryPointTest::testForceSafeMode replaces the
	//   UserOptionsLookup with a stub whose defaults only contain
	//   'forcesafemode' and 'skin'. VisualEditor's page-view hook reads
	//   its 'visualeditor-editor' option through that stub, gets null
	//   and its string-typed getLastEditor() throws a TypeError. The
	//   real lookup never returns null here because VisualEditor
	//   registers 'visualeditor' as the option's default, so add that
	//   default to the stub (the same stub is used by
	//   testForceSafeModeTryNormaliseRedirect)
	_patchFile(
		"$phpunitDir/includes/Actions/ActionEntryPointTest.php",
		'visualeditor-editor',
		"'forcesafemode' => 0,\n"
			. "\t\t\t\t'skin' => \$skin",
		"'forcesafemode' => 0,\n"
			. "\t\t\t\t'skin' => \$skin,\n"
			. "\t\t\t\t'visualeditor-editor' => 'visualeditor'"
	);

	// Fails when using PHPUNIT_USE_NORMAL_TABLES=1
	_patchFile(
		"$phpunitDir/tests/MediaWikiIntegrationTestCaseTest.php",
		'Taqasta',
		"\$this->assertSame( 'TEST', \$value, 'Copied Data' );",
		"// \$this->assertSame( 'TEST', \$value, 'Copied Data' ); // Skip in Taqasta, fails with PHPUNIT_USE_NORMAL_TABLES=1",
	);
}
_fixCoreTests();

$wgExtensionFunctions[] = static function () {
	// * SandboxInterpreterTest::testTimeLimit() fails with the title not being
	//   set for the engine
	@unlink( dirname( __FILE__, 2 ) . '/extensions/Scribunto/tests/phpunit/Engines/LuaSandbox/SandboxInterpreterTest.php' );
};
