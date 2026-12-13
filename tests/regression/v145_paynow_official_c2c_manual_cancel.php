<?php
/** Actual shipping methods + Requester + Protocol; finite DB and intercepted HTTP. No native DB/provider calls. */
declare(strict_types=1);

namespace YangSheep\Ecommerce\Shipping { interface YSShippingInterface {} }
namespace YangSheep\Ecommerce\Utils {
	final class YSLogger { public static array $rows=[]; public static function __callStatic(string $level,array $args):void { self::$rows[]=[$level,$args]; } }
}
namespace YangSheep\Ecommerce\Models {
	final class YSOrder { public static function find(int $id):?object { return (object)['id'=>$id,'total'=>'999.99']; } }
}
namespace YangSheep\YSCartPaynow\Shipping\Paynow {
	final class YSPaynowCredentials {
		public static function user_account():string { return '28229955'; }
		public static function apicode():string { return '12345678'; }
		public static function base_url():string { return 'https://testlogistic.paynow.com.tw'; }
	}
}
namespace {
	define('ABSPATH',__DIR__.'/'); define('YS_ECOMMERCE_TABLE_PREFIX','ys_ec_');
	function __($value,$domain=''){return $value;}
	function sanitize_text_field($value){return trim(strip_tags((string)$value));}
	function wp_json_encode($value,$flags=0){return json_encode($value,$flags);}
	function is_wp_error($value){return $value instanceof WP_Error;}
	final class WP_Error { public function get_error_code(){return 'synthetic';} public function get_error_message(){return 'synthetic';} }
	function wp_remote_request($url,$args){ $GLOBALS['wire'][]=[$url,$args]; return ['response'=>['code'=>200],'body'=>$GLOBALS['reply'],'headers'=>['content-type'=>'text/plain']]; }
	function wp_remote_retrieve_response_code($reply){return $reply['response']['code'];}
	function wp_remote_retrieve_header($reply,$key){return $reply['headers'][$key]??'';}
	function wp_remote_retrieve_body($reply){return $reply['body'];}
	final class CancelWireDb {
		public string $prefix='wp_',$last_error=''; public array $rows=[],$queries=[];
		public function prepare(string $sql,...$args):string {
			$key='fixture-query-'.count($this->queries); $this->queries[$key]=[$sql,$args]; return $key;
		}
		public function get_results(string $key):array {
			[$sql,$args]=$this->queries[$key];
			if (!str_contains($sql,'WHERE provider_trade_no = %s AND provider = %s AND shipping_method = %s') || count($args)!==3 || $args[1]!=='paynow') throw new \RuntimeException('Unexpected bound-label SQL ABI');
			return array_slice(array_map(static fn(array $r)=>(object)$r,array_values(array_filter($this->rows,static fn(array $r)=>$r['provider_trade_no']===$args[0] && $r['provider']===$args[1] && $r['shipping_method']===$args[2] && $r['is_cancelled']===0 && $r['status']!=='cancelled'))),0,2);
		}
	}
	$source=$argv[1]??dirname(__DIR__,2);
	foreach(['YSPaynowShipping','YSPaynowShipping711','YSPaynowShippingFamily','YSPaynowShippingHilife','YSPaynowShippingTcat','YSPaynowProtocol','YSPaynowShippingRequester'] as $class) require_once $source.'/src/Shipping/Paynow/'.$class.'.php';
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShipping711;
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingFamily;
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingHilife;
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingTcat;
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingRequester as Requester;
	$pass=0;$fail=0;
	function check(bool $ok,string $name):void { global $pass,$fail; $ok?++$pass:++$fail; echo ($ok?'PASS ':'FAIL ').$name."\n"; }
	function seed(object $method,array $overrides=[]):array {
		$db=new CancelWireDb();
		$db->rows=[array_replace(['id'=>7,'order_id'=>42,'provider'=>'paynow','shipping_method'=>$method->get_id(),'logistics_subtype'=>$method->get_service_code(),'merchant_trade_no'=>'211202115804','provider_trade_no'=>'MIJA0027C22112026083','is_cancelled'=>0,'status'=>'created','raw_response'=>'{"TotalAmount":"200","OrderNo":"211202115804"}'],$overrides)];
		$GLOBALS['wpdb']=$db; $GLOBALS['wire']=[]; $GLOBALS['reply']='S,訂單已取消';
		return ['label_id'=>7,'order_id'=>42,'provider'=>'paynow','shipping_method'=>$method->get_id(),'logistics_subtype'=>$method->get_service_code(),'merchant_trade_no'=>'211202115804','provider_trade_no'=>'MIJA0027C22112026083'];
	}
	function cancel(object $method,array $overrides=[],string $reply='S,訂單已取消'):array {
		$ctx=seed($method,$overrides);$GLOBALS['reply']=$reply; $actual=(new Requester($method))->cancel_order($ctx);
		if(!is_array($actual)) throw new \RuntimeException('Array cancellation ABI lost'); return $actual;
	}
	$m=new YSPaynowShipping711();
	check($m->get_service_code()==='01' && (new YSPaynowShippingFamily())->get_service_code()==='03' && (new YSPaynowShippingHilife())->get_service_code()==='05' && (new YSPaynowShippingTcat())->get_service_code()==='36','real four method service codes, including36');
	foreach([new YSPaynowShipping711(),new YSPaynowShippingHilife()] as $method){
		$r=cancel($method);
		check(($r['success']??null)===true && ($r['outcome']??null)==='terminal_cancelled','official exact S string accepted service'.$method->get_service_code());
		$observedWire=$GLOBALS['wire'][0]??null;
		check(count($GLOBALS['wire'])===1 && $observedWire[0]==='https://testlogistic.paynow.com.tw/api/Orderapi/CancelOrder' && $observedWire[1]['method']==='DELETE' && $observedWire[1]['headers']['Content-Type']==='application/x-www-form-urlencoded','official DELETE form and endpoint service'.$method->get_service_code());
		check(($observedWire[1]['body']??null)===['LogisticNumber'=>'MIJA0027C22112026083','sno'=>'1','PassCode'=>'02EC87F0331316C0BC5373F4BFD35FA52208B67B'],'public DOC exact PassCode uses original merchant number and amount service'.$method->get_service_code());
	}
	foreach(['取消成功','訂單已取消',json_encode('訂單已取消',JSON_UNESCAPED_UNICODE),json_encode('S,訂單已取消',JSON_UNESCAPED_UNICODE),'{"Status":"S","ErrorMsg":""}'] as $reply){
		$r=cancel($m,[],$reply); check($r['success']===true && count($GLOBALS['wire'])===1,'complete legacy/official string or object remains accepted '.json_encode($reply,JSON_UNESCAPED_UNICODE));
	}
	foreach(['F,訂單取消失敗 失敗原因: 已寄出','S,訂單已取消但失敗','S,訂單已取消，仍運送中','not cancelled','true','false','0','{"Status":"F","ErrorMsg":"synthetic rejection"}'] as $reply){
		$r=cancel($m,[],$reply); check($r['success']===false && $r['outcome']==='indeterminate' && count($GLOBALS['wire'])===1,'failure or misleading prefix cannot cancel '.json_encode($reply,JSON_UNESCAPED_UNICODE));
	}
	foreach([new YSPaynowShippingFamily(),new YSPaynowShippingTcat()] as $method){
		$r=cancel($method); check($r['success']===false && $r['outcome']==='unsupported' && count($GLOBALS['wire'])===0 && $r['message']!=='','unsupported service'.$method->get_service_code().' sends zero requests');
		$ctx=seed($method); $r=(new Requester($method))->cancel_order($ctx['provider_trade_no']); check($r===false && count($GLOBALS['wire'])===0,'old string ABI unsupported service'.$method->get_service_code().' stays bool false');
	}
	foreach([
		['raw_response'=>'{}'],
		['raw_response'=>'{"TotalAmount":"200","OrderNo":"OTHER"}'],
		['raw_response'=>'{"TotalAmount":" 200"}'],
		['raw_response'=>'{"TotalAmount":"NaN"}'],
		['raw_response'=>'{"TotalAmount":[]}'],
		['merchant_trade_no'=>''],
		['logistics_subtype'=>'03'],
		['logistics_subtype'=>'36'],
		['logistics_subtype'=>''],
	] as $index=>$override){
		$r=cancel($m,$override); check($r['success']===false && count($GLOBALS['wire'])===0,'missing/tampered original binding never falls back to changed order.total #'.$index);
	}
	$ctx=seed($m,['raw_response'=>'{"TotalAmount":"200.00","OrderNo":"211202115804"}']);
	$r=(new Requester($m))->cancel_order($ctx); $expected=strtoupper(sha1('28229955'.'211202115804'.'200.00'.'12345678'));
	check(($GLOBALS['wire'][0][1]['body']['PassCode']??null)===$expected,'original decimal amount text is preserved without float/round/current total');
	foreach([[$m,true],[new YSPaynowShippingHilife(),true],[new YSPaynowShippingFamily(),false],[new YSPaynowShippingTcat(),false]] as [$method,$supported]){
		$cap=method_exists($method,'get_label_cancellation_capability')?$method->get_label_cancellation_capability():null;
		check(is_array($cap) && array_keys($cap)===['supported','message'] && $cap['supported']===$supported && is_string($cap['message']) && ($supported || $cap['message']!==''),'same optional capability exposed to Core service'.$method->get_service_code());
	}
	check(strtoupper(sha1('28229955'.'211202115804'.'200'.'12345678'))==='02EC87F0331316C0BC5373F4BFD35FA52208B67B','independent public DOC oracle is fixed, not production hash helper');

	$ctx=seed($m);$GLOBALS['wpdb']->rows=[];$missingLabel=(new Requester($m))->cancel_order($ctx);
	check(($missingLabel['message']??null)==='沒有送出（找不到對應的 PayNow 物流單或金額）。' && count($GLOBALS['wire'])===0,'missing label retains explicit legacy not-sent message and zero wire');
	$missingOriginal=cancel($m,['raw_response'=>'{}']);
	check(count($GLOBALS['wire'])===0 && str_contains($missingOriginal['message']??'','未送出作廢') && str_contains($missingOriginal['message']??'','PayNow 後台作廢') && !str_contains($missingOriginal['message']??'','核對'),'bound label missing original data gives specific manual action without guessing or vague verification');
	echo json_encode(['pass'=>$pass,'fail'=>$fail,'boundary'=>'real methods/requester/protocol, finite bound-label DB, HTTP intercepted; no native DB/provider/site'],JSON_UNESCAPED_SLASHES)."\n";
	exit($fail?1:0);
}
