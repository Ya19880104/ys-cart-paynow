<?php
/** API-02: actual requester, intercepted HTTP and synthetic inputs; no DB/network/children. */
declare(strict_types=1);

namespace YangSheep\YSCartPaynow\Shipping\Paynow {
	final class YSPaynowShipping {
		public function __construct(private string $service='01'){}
		public function get_id():string{return '36'===$this->service?'ys_ec_paynow_ship_tcat':'ys_ec_paynow_ship_711';}
		public function get_service_code():string{return $this->service;}
		public function get_type():string{return '36'===$this->service?'home':'cvs';}
		public function get_user_account():string{return 'SYNTHETIC77';}
		public function get_apicode():string{return 'SyntheticApiCode';}
		public function get_api_base_url():string{return 'https://testlogistic.paynow.com.tw';}
	}
}
namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {public static function __callStatic($level,$args):void{}}
}
namespace {
	define('ABSPATH',__DIR__.'/');
	function __($text,$domain=''){return $text;}
	function sanitize_text_field($value){return trim(strip_tags((string)$value));}
	function wp_json_encode($value,$flags=0){return json_encode($value,$flags);}
	function is_wp_error($value):bool{return false;}
	function wp_remote_request($url,$args){
		if('https://testlogistic.paynow.com.tw/api/Orderapi/Get_Order_Info?LogisticNumber=LOG-42&sno=1'!==$url||'GET'!==($args['method']??null))throw new RuntimeException('Unexpected query boundary');
		$GLOBALS['query_calls']++;return ['response'=>['code'=>200],'headers'=>['content-type'=>'application/json'],'body'=>$GLOBALS['query_body']];
	}
	function wp_remote_retrieve_response_code($reply){return $reply['response']['code'];}
	function wp_remote_retrieve_header($reply,$name){return $reply['headers'][$name]??'';}
	function wp_remote_retrieve_body($reply){return $reply['body'];}
	$root=$argv[1]??dirname(__DIR__,2);
	require $root.'/src/Shipping/Paynow/YSPaynowProtocol.php';
	require $root.'/src/Shipping/Paynow/YSPaynowShippingRequester.php';
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShipping as Shipping;
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingRequester as Requester;
	$pass=0;$fail=0;
	function query_case(string$name,mixed$body,callable$expect,string$service='01'):void{
		global$pass,$fail;$GLOBALS['query_body']=is_string($body)?$body:json_encode($body);$GLOBALS['query_calls']=0;
		$result=(new Requester(new Shipping($service)))->query_status('LOG-42',['order_id'=>42,'provider'=>'paynow','provider_trade_no'=>'LOG-42','merchant_trade_no'=>'SYNTHETIC-42']);
		$ok=1===$GLOBALS['query_calls']&&$expect($result);$ok?$pass++:$fail++;
		echo($ok?'PASS ':'FAIL ').$name.' '.json_encode(array_intersect_key($result,array_flip(['success','outcome','status','message'])),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";
	}
	$number=['LogisticNumber'=>'LOG-42'];
	$h4=$number+['Delivery_Status'=>'配送中','PayNowLogisticCode'=>'4000'];
	$success=static fn($r)=>true===($r['success']??null)&&'4000'===($r['data']['ShipStatus']??null)&&'配送中'===($r['data']['ShipStatusMsg']??null);
	$failure=static fn($r)=>false===($r['success']??null)&&'provider_invalid'!==($r['outcome']??null);
	query_case('original H4: absent Status with matching number and carrier code succeeds',$h4,$success);
	query_case('explicit string Status0 retains H4 success',$h4+['Status'=>'0'],$success);
	query_case('absent Status preserves home description priority',$number+['PayNowLogisticCode'=>'500','Delivery_Status'=>'fallback','Detail_Status_Description'=>'宅配完成'],static fn($r)=>true===($r['success']??null)&&'500'===($r['data']['ShipStatus']??null)&&'宅配完成'===($r['data']['ShipStatusMsg']??null),'36');
	query_case('absent Status keeps a nonempty unknown carrier code observable',array_replace($h4,['PayNowLogisticCode'=>'9999']),static fn($r)=>true===($r['success']??null)&&'9999'===($r['data']['ShipStatus']??null));
	$invalid=static fn($r)=>false===($r['success']??null)&&'provider_invalid'===($r['outcome']??null)&&'invalid'===($r['status']??null)&&'LOG-42'===($r['provider_trade_no']??null)&&'1'===($r['data']['ProviderQueryStatus']??null);
	query_case('Status1 stays typed invalid even with an old carrier code',$h4+['Status'=>'1'],$invalid);
	query_case('Status1 may omit code and echoed number without becoming cancelled',['Status'=>'1'],$invalid);
	foreach([null,'',' ',false,true,0,1,'S','F','X',[],['0'],(object)['value'=>'0']]as$status){
		query_case('present Status is not an absent key: '.json_encode($status),$h4+['Status'=>$status],$failure);
	}
	foreach([null,'',' ',[],(object)['code'=>'4000']]as$code){
		foreach([false,true]as$with_status){$body=array_replace($h4,['PayNowLogisticCode'=>$code]);if($with_status)$body['Status']='0';query_case('malformed or empty carrier code '.json_encode($code).' with Status '.($with_status?'0':'absent'),$body,$failure);}
	}
	foreach([false,true]as$with_status){$body=$number;if($with_status)$body['Status']='0';query_case('missing carrier code fails with Status '.($with_status?'0':'absent'),$body,$failure);}
	query_case('absent Status does not bypass mismatched LogisticNumber',array_replace($h4,['LogisticNumber'=>'OTHER-LABEL']),$failure);
	$body=$h4;unset($body['LogisticNumber']);query_case('absent Status requires an echoed LogisticNumber',$body,$failure);
	query_case('absent Status rejects a mismatched optional LogNo',$h4+['LogNo'=>'OTHER-LABEL'],$failure);
	query_case('Status1 does not bypass an echoed number mismatch',array_replace($h4,['Status'=>'1','LogisticNumber'=>'OTHER-LABEL']),$failure);
	query_case('absent Status still respects an explicit ErrorMsg',$h4+['ErrorMsg'=>'合成查詢拒絕'],$failure);
	foreach(['{broken','null','true','0','"plain JSON string"','[]','["LOG-42","4000"]']as$body)query_case('malformed or non-object reply '.$body,$body,$failure);
	echo json_encode(['pass'=>$pass,'fail'=>$fail,'boundary'=>'actual query requester; finite HTTP only; no network/database'],JSON_UNESCAPED_SLASHES)."\n";exit($fail?1:0);
}
