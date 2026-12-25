<?php
/**
 * 店家、顧客與記錄看得到的句子：寫發生什麼事和下一步，不寫「還沒確認」這類話，不叫人聯絡誰。
 *
 * 只讀原始碼的字串常值（註解不算），另核對這版改寫的句子和 CHANGELOG 的 1.1.24 那一段。
 * 用法：php v153_paynow_message_copy_contract.php [外掛根目錄]
 */
declare(strict_types=1);

$root = isset( $argv[1] ) ? rtrim( $argv[1], '/\\' ) : dirname( __DIR__, 2 );
$pass = 0;
$fail = 0;
$check = static function ( string $name, bool $ok, $actual = null ) use ( &$pass, &$fail ): void {
	$ok ? ++$pass : ++$fail;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok ? '' : ' ' . json_encode( $actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . "\n";
};

$strings = [];
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/src', FilesystemIterator::SKIP_DOTS ) ) as $file ) {
	if ( 'php' !== $file->getExtension() ) { continue; }
	foreach ( token_get_all( (string) file_get_contents( $file->getPathname() ) ) as $token ) {
		if ( is_array( $token ) && in_array( $token[0], [ T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE ], true ) ) {
			$strings[] = [ $file->getFilename() . ':' . $token[2], $token[1] ];
		}
	}
}
$check( 'source strings were read', count( $strings ) > 100, count( $strings ) );
foreach ( [ '不確定', '無法確認', '未能確認', '尚未能', '待確認', '請確認這', '手動確認', '頁確認', '後台確認', '聯絡管理員', '聯絡客服', '請聯絡', '稍後再', '請稍候', '暫時無法', '請供應商' ] as $phrase ) {
	$found = array_values( array_map( static fn( array $row ): string => $row[0], array_filter( $strings, static fn( array $row ): bool => str_contains( $row[1], $phrase ) ) ) );
	$check( 'no message says ' . $phrase, [] === $found, $found );
}

$all = implode( "\n", array_column( $strings, 1 ) );
foreach ( [
	'settings page: status URL was not generated' => '貨態回傳網址沒有產生。請重新整理本頁，網址出現後再填到 PayNow 後台。',
	'order list: FamilyMart label'                => 'PayNow 全家店到店不支援系統作廢，請到 PayNow 後台作廢物流單。',
	'checkout: store was not saved'               => '門市沒有存到，請再選一次。',
	'log: completion failed midway'               => 'PayNow 取貨後自動完成訂單時發生錯誤，訂單狀態以訂單頁為準。要完成訂單請到訂單頁改狀態。',
	'log: completion failed after the receipt'    => 'PayNow 貨態已記錄，自動完成訂單時發生錯誤，訂單狀態以訂單頁為準。要完成訂單請到訂單頁改狀態；PayNow 重送同一通知時也會再處理。',
	'log: completion was not written'             => 'PayNow 取貨後自動完成訂單沒有寫入成功，訂單狀態沒有變更。要完成訂單請到訂單頁改狀態。',
	'log: completion kept losing to other edits'  => 'PayNow 取貨後自動完成訂單時一直遇到其他操作同時改動，沒有自動完成。要完成訂單請到訂單頁改狀態。',
	'server log: callback was not finished'       => 'PayNow 貨態通知這次沒有處理完成，已回覆 503 讓 PayNow 重送。',
] as $name => $sentence ) {
	$check( $name, str_contains( $all, $sentence ) );
}

$changelog = str_replace( "\r\n", "\n", (string) file_get_contents( $root . '/CHANGELOG.md' ) );
$section_1124     = preg_match( '/^## \[1\.1\.24\][^\n]*\n.*?(?=^## \[)/ms', $changelog, $match ) ? $match[0] : '';
$check( 'CHANGELOG 1.1.24 section states the upgrade notes', str_contains( $section_1124, '免運門檻' ) && str_contains( $section_1124, '先更新核心' ) );
// 作廢與訪客 Email 必填要的核心能力從 3.0.2.1.7 開始有，但 3.0.2.1.7 沒有公開發布；店家拿得到的是 3.0.5，所以寫 3.0.5。
$check( 'CHANGELOG 1.1.24 section names the published core 3.0.5', 4 === substr_count( $section_1124, '核心 3.0.5' ) && ! str_contains( $section_1124, '3.0.2.1.7' ), substr_count( $section_1124, '核心 3.0.5' ) );
// 核心 3.0.2.1.6 要物流商取消成功才建新單，1.1.24 在沒有人工作廢政策的核心不送作廢，所以這兩項在 3.0.2.1.6 會被擋下。
$check( 'CHANGELOG 1.1.24 section says rebuild and store reselection need core 3.0.5', str_contains( $section_1124, '「重新取單」與「重選超商」需要 YS CART 核心 3.0.5 以上。核心還在 3.0.2.1.6 時，這兩項會被擋下，請先更新核心。' ) );
// 1.1.24 在任何核心上，取消訂單都不會作廢 PayNow 物流單：3.0.2.1.6 會呼叫外掛但外掛回 unsupported 不送出；3.0.5 只記一則手動作廢提醒，不呼叫外掛。
// 第一段要把 1.1.20～1.1.22 寫過的作廢、重新取單、重選超商與取消訂單連動收回到這一段，不能讓舊段的「搭配 3.0.2.1.6 可用」繼續成立。
$check( 'CHANGELOG 1.1.24 section overrides cancel, rebuild, reselection and order-cancel linkage from 1.1.20-1.1.22', str_contains( $section_1124, '其中作廢物流單、重新取單、重選超商與取消訂單連動以這一段為準：作廢物流單、重新取單與重選超商需要核心 3.0.5；' ) );
$check( 'CHANGELOG 1.1.24 section says cancelling an order does not void the PayNow label', str_contains( $section_1124, '取消訂單不會自動作廢 PayNow 物流單，7-ELEVEN、萊爾富物流單要作廢請在物流資訊卡按「作廢物流單」，全家、黑貓請到 PayNow 後台作廢。' ) );
$section_1122 = preg_match( '/^## \[1\.1\.22\][^\n]*\n.*?(?=^## \[)/ms', $changelog, $match_1122 ) ? $match_1122[0] : '';
$check( 'CHANGELOG 1.1.22 defers cancel, rebuild and order-cancel linkage to 1.1.24', str_contains( $section_1122, '作廢物流單、未交寄重新取單與取消訂單連動，以 1.1.24 段為準。' ) && ! str_contains( $section_1122, '作廢物流單需要的核心版本' ), $section_1122 );
$check( 'CHANGELOG 1.1.24 section says creation still needs Status S', str_contains( $section_1124, 'Status=S' ) && ! str_contains( $section_1124, '建單回覆沒有 Status' ) );
$check( 'CHANGELOG has no open question', ! str_contains( $changelog, '待確認' ) );
// 寫成「核心 x.y.z」的版本都要是店家拿得到的公開版；3.0.2.1.5 併進 3.0.2.1.6 公開，3.0.2.1.7 併進 3.0.5，都沒有單獨發布。
preg_match_all( '/核心 ([0-9]+(?:\.[0-9]+)+)/u', $changelog, $core_versions );
$unpublished = array_values( array_diff( array_unique( $core_versions[1] ), [ '3.0.2', '3.0.2.1', '3.0.2.1.6', '3.0.5' ] ) );
$check( 'CHANGELOG names only published core versions', [] !== $core_versions[1] && [] === $unpublished, $unpublished );
$check( 'CHANGELOG 1.1.22 says 3.0.2.1.5 was folded into 3.0.2.1.6', str_contains( $changelog, '搭配核心 3.0.2.1.6 以上使用' ) && str_contains( $changelog, '3.0.2.1.5 沒有單獨公開發布，這些核心功能隨 3.0.2.1.6 提供' ) );
$readme = (string) file_get_contents( $root . '/README.md' );
$check( 'README says a missing customer email stops before sending', ! str_contains( $readme, '收件人電子郵件送空白' ) && str_contains( $readme, '這張訂單沒有收件人 Email，PayNow 要求必填。請在訂單補上顧客 Email，再建立物流單' ) );

echo "v153 paynow message copy contract PASS=$pass FAIL=$fail\n";
exit( $fail ? 1 : 0 );
