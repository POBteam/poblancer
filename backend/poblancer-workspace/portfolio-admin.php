<?php
defined('ABSPATH')||exit;
final class POB_Portfolio_Admin {
 public static function boot(){
  add_action('add_meta_boxes',function(){
   if(!current_user_can('manage_options'))return;
   add_meta_box('pob-qa-review','POBlancer QA Review: CV, Portfolio Links & Track Switch',[__CLASS__,'render_qa'],'freelancer','normal','high');
   foreach(['freelancer','service'] as $type)add_meta_box('pob-video-portfolio','POBlancer video portfolio',[__CLASS__,'render'],$type,'normal','default');
  });
  foreach(['freelancer','service'] as $type)add_action('save_post_'.$type,[__CLASS__,'save'],30,2);
  add_filter('manage_freelancer_posts_columns',[__CLASS__,'columns']);
  add_action('manage_freelancer_posts_custom_column',[__CLASS__,'column_value'],10,2);
  add_action('admin_notices',function(){$key='pob_portfolio_admin_'.get_current_user_id();$message=get_transient($key);if($message){delete_transient($key);echo '<div class="notice notice-error"><p>'.esc_html($message).'</p></div>';}});
 }
 public static function columns($cols){
  $cols['pob_qa_status']='QA Review';
  return $cols;
 }
 public static function column_value($col,$post_id){
  if($col!=='pob_qa_status')return;
  $vetted=class_exists('POB_Portfolio_Links')&&POB_Portfolio_Links::is_vetted($post_id);
  $links=class_exists('POB_Portfolio_Links')?POB_Portfolio_Links::rows($post_id):[];
  $cvs=(array)get_post_meta($post_id,'_freelancer_cv_attachment',true);
  $cvs=array_filter($cvs);
  $switch=get_post_meta($post_id,'_pob_tier_switch_request',true);
  if($vetted){
   echo '<span style="display:inline-block;padding:2px 8px;border-radius:99px;background:#ecfdf3;color:#065f46;font-weight:600">QA Approved</span>';
  }elseif(!empty($links)||!empty($cvs)){
   echo '<span style="display:inline-block;padding:2px 8px;border-radius:99px;background:#fff7ed;color:#9a3412;font-weight:600">Needs QA Review</span>';
  }else{
   echo '<span style="color:#666">No submission</span>';
  }
  if($switch){
   echo '<div style="margin-top:4px;font-size:11px;color:#312e81"><strong>Switch:</strong> '.esc_html($switch).'</div>';
  }
 }
 public static function render_qa($post){
  if(!class_exists('POB_Portfolio_Links'))return;
  wp_nonce_field('pob_qa_review_'.$post->ID,'pob_qa_review_nonce');
  $links=POB_Portfolio_Links::rows($post->ID);
  $vetted=POB_Portfolio_Links::is_vetted($post->ID);
  $switch_req=get_post_meta($post->ID,'_pob_tier_switch_request',true);
  $switch_at=get_post_meta($post->ID,'_pob_tier_switch_requested_at',true);
  $cvs=(array)get_post_meta($post->ID,'_freelancer_cv_attachment',true);
  $cvs=array_filter($cvs);
  echo '<div style="padding:10px 12px;border-radius:6px;margin-bottom:14px;background:'.($vetted?'#ecfdf3':'#fff7ed').';border:1px solid '.($vetted?'#86efac':'#fdba74').'">';
  echo '<strong>Status:</strong> '.($vetted?'QA Approved (CV and vetted non-social links are visible on public profile)':'Pending QA Review (Uploaded CV PDF and submitted portfolio links are hidden from public profile)');
  echo '</div>';
  if($switch_req){
   echo '<div style="background:#f5f3ff;border:1px solid #bbb6f4;padding:10px 12px;border-radius:6px;margin-bottom:14px"><strong>Tier Switch Request:</strong> '.esc_html($switch_req).($switch_at?' <em>('.esc_html($switch_at).')</em>':'').'</div>';
  }
  echo '<h4 style="margin:12px 0 8px">Uploaded CV / Resume Files (Inspect for phone/email/links before approving)</h4>';
  if(empty($cvs)){
   echo '<p style="color:#666">No CV or portfolio PDF uploaded yet.</p>';
  }else{
   echo '<ul style="margin:0 0 14px 18px;list-style:disc">';
   foreach($cvs as $att_id=>$url){
    $label=basename((string)wp_parse_url($url,PHP_URL_PATH))?:'CV Attachment #'.absint($att_id);
    echo '<li><strong>'.esc_html($label).'</strong> &nbsp; <a class="button button-small" href="'.esc_url($url).'" target="_blank" rel="noopener noreferrer">Open / Inspect CV &#8599;</a></li>';
   }
   echo '</ul>';
  }
  echo '<p style="padding:10px;background:#f9fafb;border:1px solid #e5e7eb;border-radius:6px"><label><input type="checkbox" name="pob_portfolio_vetted" value="1" '.checked($vetted,true,false).'> <strong>QA Approved for Public Profile Display</strong> (allows uploaded CV and non-social portfolio links below to show on the public profile; social media profile pages stay internal)</label></p>';
  echo '<input type="hidden" name="pob_portfolio_links_present" value="1">';
  echo '<h4 style="margin:16px 0 8px">Submitted Portfolio, Past Jobs &amp; Work Review Links</h4>';
  for($j=0;$j<12;$j++){$l=$links[$j]??[];echo '<fieldset style="padding:10px 0;border-bottom:1px solid #eee"><legend>Submitted Link '.($j+1).'</legend><p><label>Label <input class="widefat" name="pob_portfolio_links['.$j.'][title]" maxlength="100" value="'.esc_attr($l['title']??'').'"></label></p><p><label>URL <input class="widefat" type="url" name="pob_portfolio_links['.$j.'][url]" value="'.esc_attr($l['url']??'').'"></label></p></fieldset>';}
 }
 public static function render($post){$rows=(array)get_post_meta($post->ID,POB_Video_Portfolio::META,true);wp_nonce_field('pob_portfolio_admin_'.$post->ID,'pob_portfolio_nonce');echo '<p>Edit the same videos shown in the React freelancer profile or service gallery. Enter YouTube, public Instagram, or public Facebook video links. Blank rows are ignored. Check Remove to delete a video.</p><input type="hidden" name="pob_portfolio_revision" value="'.esc_attr(hash('sha256',wp_json_encode(array_values($rows)))).'">';
  for($i=0;$i<12;$i++){$r=$rows[$i]??[];echo '<fieldset style="padding:12px 0;border-bottom:1px solid #ddd"><legend>Video '.($i+1).'</legend><p><label>Title <input class="widefat" name="pob_portfolio['.$i.'][title]" maxlength="100" value="'.esc_attr($r['title']??'').'"></label></p><p><label>Video link <input class="widefat" type="url" name="pob_portfolio['.$i.'][url]" value="'.esc_attr($r['url']??'').'" '.(!empty($r['attachment_id'])?'readonly':'').'></label></p><input type="hidden" name="pob_portfolio['.$i.'][attachment_id]" value="'.absint($r['attachment_id']??0).'"><label>Format <select name="pob_portfolio['.$i.'][aspect]"><option value="16:9" '.selected($r['aspect']??'16:9','16:9',false).'>Landscape 16:9</option><option value="9:16" '.selected($r['aspect']??'','9:16',false).'>Portrait 9:16</option></select></label> <label><input type="checkbox" name="pob_portfolio['.$i.'][remove]" value="1"> Remove</label></fieldset>';}
 }
 public static function save($id,$post){
  if(!current_user_can('manage_options')||!current_user_can('edit_post',$id)||wp_is_post_revision($id)||(defined('DOING_AUTOSAVE')&&DOING_AUTOSAVE))return;
  if(isset($_POST['pob_portfolio_nonce'])&&wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['pob_portfolio_nonce'])),'pob_portfolio_admin_'.$id)){
   $rows=[];foreach((array)wp_unslash($_POST['pob_portfolio']??[]) as $row)if(is_array($row)&&empty($row['remove'])&&(!empty($row['url'])||!empty($row['attachment_id'])))$rows[]=$row;
   $clean=POB_Video_Portfolio::normalize($rows,(int)$post->post_author);if(is_wp_error($clean)){set_transient('pob_portfolio_admin_'.get_current_user_id(),$clean->get_error_message(),120);return;}
   global $wpdb;$lock='pob_video_portfolio_'.$id;if((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,3)',$lock))!==1){set_transient('pob_portfolio_admin_'.get_current_user_id(),'The video portfolio is being edited. Reload and try again.',120);return;}
   try{wp_cache_delete($id,'post_meta');$before=get_post_meta($id,POB_Video_Portfolio::META,true);$before=is_array($before)?array_values($before):[];if(($_POST['pob_portfolio_revision']??'')!==hash('sha256',wp_json_encode($before))){set_transient('pob_portfolio_admin_'.get_current_user_id(),'The video portfolio changed. Reload before saving it.',120);return;}if($before!==$clean)update_post_meta($id,POB_Video_Portfolio::META,$clean);}finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
  }
  if($post->post_type==='freelancer'&&!empty($_POST['pob_portfolio_links_present'])&&isset($_POST['pob_qa_review_nonce'])&&wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['pob_qa_review_nonce'])),'pob_qa_review_'.$id)&&class_exists('POB_Portfolio_Links')){
   $clean_links=POB_Portfolio_Links::normalize((array)wp_unslash($_POST['pob_portfolio_links']??[]));
   if(!is_wp_error($clean_links)){
    update_post_meta($id,POB_Portfolio_Links::META,$clean_links);
    POB_Portfolio_Links::sync_video_links($id,$clean_links,(int)$post->post_author);
   }
   if(!empty($_POST['pob_portfolio_vetted'])){update_post_meta($id,POB_Portfolio_Links::VETTED_META,'1');}else{delete_post_meta($id,POB_Portfolio_Links::VETTED_META);}
  }
 }
}
POB_Portfolio_Admin::boot();
