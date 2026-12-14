<?php
// Standalone fixture. No WordPress database or network required.
function absint($v){return abs((int)$v);}
define('ABSPATH', __DIR__);
function add_action(...$args){}
function wp_parse_url(...$args){return parse_url(...$args);}
function wp_json_encode($x){return json_encode($x);}
function sanitize_text_field($x){return trim($x);}
function esc_url_raw($x){return $x;}
function get_post_type($id){return $id===10?'service':'freelancer';}
function get_post_status($id){return 'publish';}
function get_post_field($key,$id){return 3;}
function get_post_meta($id,$key,$single){global $meta;return $meta[$id][$key]??'';}
function is_wp_error($v){return $v instanceof WP_Error;}
class WP_Error{function __construct(...$args){}}
class WP_REST_Response{function __construct(public $data){}function header(...$args){}}
class WP_Freeio_User{static function get_user_id(){return 5;}static function get_freelancer_by_user_id($user){return $user===5?9:8;}}
class POB_Addons{static function permission(){return true;}}
require __DIR__.'/../backend/poblancer-workspace/video-portfolio.php';
require __DIR__.'/../backend/poblancer-workspace/portfolio-links.php';
function check($ok){if(!$ok)throw new Exception('Portfolio regression at '.debug_backtrace()[0]['line']);}
function read_gig(){return POB_Video_Portfolio::read(['id'=>10,'context'=>'view'])->data['items'];}
$meta[10][POB_Video_Portfolio::META]=POB_Video_Portfolio::normalize([['url'=>'https://vimeo.com/123456789']],3);
$meta[8][POB_Video_Portfolio::META]=POB_Video_Portfolio::normalize([['url'=>'https://youtube.com/shorts/abcdefghijk'],['url'=>'https://vimeo.com/123456789']],3);
$links=$meta[8][POB_Portfolio_Links::META]=[['title'=>'Sample','url'=>'https://instagram.com/reel/abcde/'],['title'=>'Website','url'=>'https://example.com']];
check(count(read_gig())===2);
check(POB_Portfolio_Links::public_rows(8)===[]);
$meta[8]['_pob_public_links_revision']=hash('sha256',wp_json_encode($links));
check(array_column(read_gig(),'provider')===['vimeo','youtube','instagram']);
check(array_column(read_gig(),'aspect')===['16:9','9:16','9:16']);
check(array_column(read_gig(),'url')===[]);
check(POB_Portfolio_Links::public_rows(8)===[$links[1]]);
check(!POB_Portfolio_Links::is_vetted(8));
foreach(['POB_Video_Portfolio','POB_Portfolio_Links'] as $class){
 check(is_wp_error($class::read(['id'=>8,'context'=>'edit'])));
 check(!is_wp_error($class::read(['id'=>9,'context'=>'edit'])));
}
check(is_wp_error(POB_Video_Portfolio::normalize([['url'=>'https://vimeo.com.example.com/123456']],5)));
echo "Portfolio checks passed\n";
