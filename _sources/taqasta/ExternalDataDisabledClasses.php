<?php
/**
 * Default $wgExternalDataDisabledClasses for Taqasta.
 *
 * ExternalData already disables EDConnectorExe in extension.json.
 * This file adds every other concrete connector and parser. The image build
 * checks that the two lists together cover all of those classes. A wiki
 * re-enables a class by setting that key to false in its own LocalSettings.php.
 *
 * @file
 */

$reason = 'Disabled by default in Taqasta. Set this key to false in'
	. ' LocalSettings.php if the wiki needs it.';

return [
	'EDConnectorDirectory' => $reason,
	'EDConnectorDirectoryWalker' => $reason,
	'EDConnectorDummy' => $reason,
	'EDConnectorFile' => $reason,
	'EDConnectorInline' => $reason,
	'EDConnectorLdap' => $reason,
	'EDConnectorMongodb' => $reason,
	'EDConnectorOdbc' => $reason,
	'EDConnectorOdbcMssql' => $reason,
	'EDConnectorPostgresql' => $reason,
	'EDConnectorPreparedMysql' => $reason,
	'EDConnectorPreparedOdbc' => $reason,
	'EDConnectorPreparedPostgresql' => $reason,
	'EDConnectorSoap' => $reason,
	'EDConnectorSql' => $reason,
	'EDConnectorSqlite' => $reason,
	'EDConnectorWeb' => $reason,
	'EDParserAuto' => $reason,
	'EDParserCSV' => $reason,
	'EDParserGFF' => $reason,
	'EDParserHTMLwithCSS' => $reason,
	'EDParserHTMLwithXPath' => $reason,
	'EDParserIni' => $reason,
	'EDParserJSONsimple' => $reason,
	'EDParserJSONwithJSONPath' => $reason,
	'EDParserPhar' => $reason,
	'EDParserRar' => $reason,
	'EDParserRegex' => $reason,
	'EDParserText' => $reason,
	'EDParserXMLsimple' => $reason,
	'EDParserXMLwithXPath' => $reason,
	'EDParserYAMLsimple' => $reason,
	'EDParserYAMLwithJSONPath' => $reason,
	'EDParserZip' => $reason,
];
