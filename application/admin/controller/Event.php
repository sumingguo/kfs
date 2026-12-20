<?php

namespace app\admin\controller;

use app\admin\model\Comment;
use app\admin\model\CommentDetail;
use app\admin\model\Distribute;
use app\admin\model\RestSetting;
use app\admin\model\TplService;
use app\admin\model\Visiter;
use app\admin\model\WechatPlatform;
use app\common\lib\Storage;
use app\common\lib\storage\StorageException;
use app\platform\model\Admin;
use app\platform\model\Business;
use app\platform\model\Service;
use EasyWeChat\Core\Exception;
use think\Controller;
use app\admin\model\Admins;
use app\extra\push\Pusher;
use app\admin\iplocation\Ip;
use EasyWeChat\Foundation\Application;
use think\Db;
use think\Log;
use think\Request;
use think\Session;
use think\Lang;
use app\admin\controller\Set;
use app\admin\model\Chats;

header('Access-Control-Allow-Origin:*');
/**
 * 跨域公用控制器.
 */
class Event extends Controller
{
    protected $base_root = null;

    protected $lang_array = [];

	// 将配置改为从配置文件读取
	private $ai_config = [];

    public function _initialize()
    {
        parent::_initialize();
		// 加载AI配置
		$this->ai_config = config('ai_deploy');

		// 加载Dify AI配置
		$this->dify_ai_config = config('ai_deploys');

        $basename = request()->root();
        if (pathinfo($basename, PATHINFO_EXTENSION) == 'php') {
            $basename = dirname($basename);
        }
        $this->base_root = $basename;
        if($this->request->param('business_id')&&$this->request->param('visiter_id')){
            $business_id = $this->request->param('business_id');
            $visiter_id = $this->request->param('visiter_id');
            $business = Db::table('wolive_business')->where('id', $business_id)->find();
            $visiter_lang = Db::name('wolive_visiter')->where('visiter_id', $visiter_id)->value('lang');
            if($visiter_lang){
                $business['lang'] = $visiter_lang;
            }else{
                if(session('user_lang')) $business['lang'] = session('user_lang');
            }
            $this->lang_array = Lang::load(APP_PATH.'lang/'.$business['lang'].'.php');
        }else{
            if(session('user_lang')) $this->serverLang = session('user_lang');
            $this->lang_array = Lang::load(APP_PATH.'lang/'.$this->serverLang.'.php');
        }
    }

    /**
     * 离线，在线监控类.
     *
     * @returngetanswer void
     */
    public function index()
    {
        // pusher 访问的 地址
        $sarr = parse_url(ahost);
        if ($sarr['scheme'] == 'https') {
            $state = true;
        } else {
            $state = false;
        }

        $app_key = app_key;
        $app_secret = app_secret;
        $app_id = app_id;
        $options = array(
            'encrypted' => $state
        );
        $host = ahost;
        $port = aport;

        $pusher = new Pusher(
            $app_key,
            $app_secret,
            $app_id,
            $options,
            $host,
            $port
        );

        $webhook_signature = $_SERVER ['HTTP_X_PUSHER_SIGNATURE'];

        $body = file_get_contents('php://input');
        $expected_signature = hash_hmac('sha256', $body, $app_secret, false);

        if ($webhook_signature == $expected_signature) {

            $payload = json_decode($body, true);
            foreach ($payload['events'] as $event) {
                // 通知离线
                if ($event['name'] == 'channel_removed') {
                    // 客服 离线
                    if (strpos($event['channel'], 'kefu') === 0) {
                        $channel = str_replace('kefu', 'se', $event['channel']);
                        $id = str_replace('kefu', '', $event['channel']);
                        $pusher->trigger($channel, 'logout', array('message' => $this->lang_array['service_offline']));
                        $res = Admins::table('wolive_service')->where('service_id', $id)->update(['state' => 'offline']);

                    } elseif (strpos($event['channel'], 'cu') === 0) {
                        // 访客 离线
                        $channel = str_replace('cu', '', $event['channel']);

                        $newstr = pack("H*", $channel);

                        $data = explode("/", $newstr);
                        $res = Admins::table("wolive_queue")->where(['visiter_id' => $data[0], 'business_id' => $data[1]])->find();
                        Admins::table("wolive_queue")->where(['visiter_id' => $data[0], 'business_id' => $data[1]])->update(['remind_tpl'=>0,'remind_comment'=>0]);
                        $id = $res['service_id'];

                        $arr = array(
                            'chas' => $channel
                        );
                        $pusher->trigger("kefu" . $id, 'logout', array('message' => $arr));


                        $res2 = Admins::table("wolive_visiter")->where("channel", $channel)->update(["state" => 'offline']);
                    }
                }

                // 通知在线
                if ($event["name"] == "channel_added") {

                    if (strpos($event['channel'], 'kefu') === 0) {
                        // 通知 访客，客服在线
                        $channel = str_replace('kefu', 'se', $event['channel']);
                        $id = str_replace('kefu', '', $event['channel']);
                        $res = Admins::table('wolive_service')->where('service_id', $id)->update(['state' => 'online']);
                        $pusher->trigger($channel, 'geton', array('message' => $this->lang_array['service_online']));

                    } elseif (strpos($event['channel'], 'cu') === 0) {
                        // 通知 客服 ，访客在线
                        $channel = str_replace('cu', '', $event['channel']);

                        $newstr = pack("H*", $channel);

                        $data = explode("/", $newstr);

                        $res = Admins::table("wolive_queue")->where(['visiter_id' => $data[0], 'business_id' => $data[1]])->find();

                        $id = $res['service_id'];
                        $arr = array(
                            'chas' => $channel
                        );
                        $pusher->trigger("kefu" . $id, 'geton', array('message' => $arr));

                        $res2 = Admins::table("wolive_visiter")->where("channel", $channel)->update(["state" => 'online']);
                    }
                }
            }
            header("Status: 200 OK");
        } else {
            header("Status: 401 Not authenticated");
        }
    }


    /**
     *  注册接口
     *
     * @return string
     */
    public function registApi()
    {

        $post = $_POST;

        $time = time();

        if ($time - $post['timestamp'] > 60) {

            $data = ['code' => 1, 'msg' => '注册验证超时！'];
            return json_encode($data);
        }

        $token = md5($post['user_name'] . registToken . $post['timestamp']);

        if ($token == $post['token']) {

            if (!$post['nick_name']) {
                $post['nick_name'] = "管理员" . $post['user_name'];
            }

            if (!$post['business_id']) {
                $post['business_id'] = $post['user_name'];
            }

            $arr = [
                'user_name' => $post['user_name'],
                'nick_name' => $post['nick_name'],
                'avatar' => $post['avatar'],
                'business_id' => $post['business_id'],
                'password' => $post['password'],
            ];

            $debug = Admins::table('wolive_service')->insert($arr);

            $data = ['code' => 0, 'msg' => 'success'];

            return json_encode($data);

        } else {

            $data = ['code' => 1, 'msg' => '注册token验证失败！'];

            return json_encode($data);
        }
    }


    /**
     * 处理访客和客服之间的聊天消息。
     * 负责消息格式化、发送和自动回复。
     *
     * @return array 响应数据
     */
    public function chat()
    {
        // 获取POST请求数据
        $arr = $_POST;

        // 确定Pusher连接的主机URL
        if (!ahost) {
            // 如果ahost未配置，确定是否使用HTTPS
            $http_type = ((isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] == 'on') ||
                (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] == 'https')) ? 'https://' : 'http://';

            // 从当前服务器主机构建域名
            $domain = $http_type . $_SERVER['HTTP_HOST'];
        } else {
            // 使用配置好的主机
            $domain = ahost;
        }

        // 解析域名URL
        $sarr = parse_url($domain);

        // 根据URL方案确定连接是否应该加密
        if ($sarr['scheme'] == 'https') {
            $state = true;
        } else {
            $state = false;
        }

        // Pusher配置 - 这些常量在应用程序的其他地方定义
        $app_key = app_key;
        $app_secret = app_secret;
        $app_id = app_id;
        $options = array(
            'encrypted' => $state
        );
        $host = $domain;
        $port = aport;

        // 初始化Pusher客户端用于实时通信
        $pusher = new Pusher(
            $app_key,
            $app_secret,
            $app_id,
            $options,
            $host,
            $port
        );

        // 查找此访客和企业的服务/队列记录
        $service = Admins::table('wolive_queue')
            ->where('business_id', $arr['business_id'])
            ->where('visiter_id', $arr['visiter_id'])
            ->where('state', 'normal')
            ->find();

        // 获取访客的语言偏好，或使用默认企业语言
        $visiter_lang = Db::name('wolive_visiter')->where('visiter_id', $arr['visiter_id'])->value('lang');
        if($visiter_lang){
            $lang = $visiter_lang;
        }else{
            $lang = Db::table('wolive_business')->where('id', $arr['business_id'])->value('lang');
            if(session('user_lang')) $lang = session('user_lang');
        }

        // 检查消息是否包含禁用词
        $banword = Db::table('wolive_banword')
            ->where(['business_id'=>$arr['business_id'],'lang'=>$lang,'status'=>1])
            ->whereLike('keyword',"%{$arr['content']}%")
            ->find();

        // 如果发现禁用词，返回错误
        if($banword) return array('code' => 1, 'msg' => $this->lang_array['banword_tip']);

        // 从服务记录中获取service_id，如果未找到则为null
        $service_id = $service ? $service['service_id'] : null;

        // 检查请求中的service_id是否与数据库中的匹配
		if ($service_id != $arr['service_id']) {
			if (!empty($service_id)) {
				// 服务存在但与请求的不匹配
				// 这意味着访客试图与不同的客服交谈

				// 从语言文件中获取机器人错误响应
				$rebot_int = $this->lang_array['robot_error'];

				// 根据消息内容检查自动机器人回复
				$robot = Db::table('wolive_robot')
					->where('business_id', $arr['business_id'])
					->where('lang', $lang)
					->whereLike('keyword',"%{$arr['content']}%")
					->order('sort asc')
					->find();

				// 确定回复内容
				if($robot){
					if(($robot['status'] == 1 && $arr['content']==$robot['keyword']) || $robot['status'] == 0){
						$reply = $robot['reply'];
					}else{
						// 如果没有精确匹配，使用随机机器人错误消息
						$reply = $rebot_int[array_rand($rebot_int,1)];
					}
				}else{
					// 如果没有找到机器人回复，使用随机机器人错误消息
					$reply = $rebot_int[array_rand($rebot_int,1)];
				}

				// 通过编码访客ID和企业ID创建通道标识符
				$channel = bin2hex($arr['visiter_id'] . '/' . $arr['business_id']);

				// 创建机器人回复数组
				$robot_arr = array(
					'visiter_id' => $arr['visiter_id'],
					'content' => $reply,
					'unstr' => md5(uniqid()),  // 消息的唯一标识符
					'business_id' => $arr['business_id'],
					'service_id' => $arr['service_id'],
					'direction' => 'to_visiter',  // 消息方向（发给访客）
					'timestamp' => time()+5,  // 时间戳，延迟5秒
					'type' => 2,  // 消息类型2（机器人消息）
				);

				// 将机器人消息插入数据库并获取其ID
				$cid = Db::table('wolive_chats')->insertGetId($robot_arr);
				$robot_arr['cid'] = $cid;
				$robot_arr['tip'] = '';
				$robot_arr['avatar'] = '/assets/images/index/ai_service.png';  // 机器人头像

				// 触发Pusher事件，将消息发送给访客
				$pusher->trigger("cu" . $channel, 'my-event', array('message' => $robot_arr));

				// 返回成功
				$returndata = ['code' => 0, 'msg' => 'success'];
				return $returndata;
			} else {
                // 没有活动的服务，检查是否有可以重新打开的已完成会话
                $data = ['state' => 'normal'];
                $qid = Admins::table('wolive_queue')
                    ->where('business_id', $arr['business_id'])
                    ->where('visiter_id', $arr['visiter_id'])
                    ->where('state', 'complete')
                    ->order('qid', 'desc')
                    ->value('qid');

                if ($qid) {
                    // 重新打开已完成的会话
                    Admins::table('wolive_queue')->where('qid', $qid)->update($data);
                    $service_id = $arr['service_id'];
                } else {
                    // 未找到会话，返回错误
                    $returndata = ['code' => 1, 'msg' => $this->lang_array['say_is_off'], 'id' => $service_id];
                    return $returndata;
                }
            }
        }

        // 向消息数据添加时间戳和service_id
        $arr["timestamp"] = time();
        $arr['service_id'] = $service_id;

        /**
         * 辅助函数，用于从HTML标签中提取属性
         * 用于处理消息中的图像标签
         *
         * @param string $tag HTML标签
         * @return array 提取的属性
         */
        function extract_attrib($tag)
        {
            preg_match_all('/(id|alt|title|src)=("[^"]*")/i', $tag, $matches);

            $ret = array();
            foreach ($matches[1] as $i => $v) {
                $ret[$v] = $matches[2][$i];
            }
            return $ret;
        }

        // 如果不在调试模式下，处理消息内容
        if (!isset($arr['debug'])) {
            // 获取原始内容
            $content = $arr["content"];

            // 在内容中查找所有图像标签
            $values = preg_match_all('/<img.*\>/isU', $content, $out);

            if ($values) {
                // 如果找到图像，处理它们
                $img = $out[0];

                if ($img) {
                    $chats = "";

                    foreach ($img as $v) {
                        // 从图像标签中提取属性
                        $attr = extract_attrib($v);
                        $src = $attr["src"];

                        if ($src) {
                            // 根据源创建新的图像标签
                            if (strpos($src, "emo_")) {
                                // 表情图像
                                $newimg = "<img src={$src}>";
                            } else {
                                // 普通图像
                                $newimg = "<img src={$src}>";
                            }
                        }
                        $chats .= $newimg;
                    }
                }
            } else {
                $chats = "";
            }

            // 从原始内容中删除所有图像标签
            $newstr = preg_replace('/<img.*\>/isU', "", $content);

            // 检查音频标签
            $values2 = preg_match_all('/<audio.*\>/isU', $content, $out);

            // 检查锚点标签
            $vas = preg_match_all('/<a.*\>/isU', $content, $array2);

            // 如果没有音频或锚点标签，转义HTML特殊字符
            if (!$values2 && !$vas) {
                $newstr = htmlspecialchars($newstr);
            }

            // 合并处理后的图像和文本
            $arr["content"] = $chats . $newstr;
        }

        try {
            // 获取访客信息
            $visiter = Db::table('wolive_visiter')->where('visiter_id', $arr['visiter_id'])->find();
            $arr['channel'] = $visiter['channel'];

            // 如果需要，翻译内容
            $arr['content_trans'] = $this->isTrans($arr['content'], 'zh', $arr['business_id']);

            // 设置消息方向
            $arr['direction'] = 'to_service';

            // 创建聊天模型实例
            $chatModel = new Chats();

            // 将消息保存到数据库并触发实时通知
            if($chatModel->allowField(true)->save($arr)){
                $pusher->trigger('kefu' . $service_id, 'cu-event', array('message' => $arr));
            }

            // 清理不必要的字段
            unset($arr['record']);
            unset($arr['avatar']);
            unset($arr['channel']);

            if (isset($arr['debug'])) {
                unset($arr['debug']);
            }

            // 获取微信平台、服务和企业信息以进行通知
            $wechat = WechatPlatform::get(['business_id'=>$arr['business_id']]);
            $service_data = Service::get($service_id);
            $business = Business::get($arr['business_id']);
            $sended = $service['remind_tpl'];

            // 如果启用，发送微信模板消息通知
            if (!empty($sended) && $business['template_state']=='open') {
                TplService::send(
                    $arr["business_id"],
                    $service_data['open_id'],
                    url('weixin/login/callback', ['business_id'=>$arr['business_id'], 'service_id'=>$service_id], true, true),
                    $wechat['msg_tpl'],
                    [
                        "first"  => "你有一条新的客户信息!",
                        "keyword1" => $visiter["visiter_name"] ? $visiter["visiter_name"] : '游客'.$arr['visiter_id'],
                        "keyword2" => date('Y-m-d H:i:s', time()),
                        "keyword3" => $arr["content"],
                        "remark" => $business['business_name']."提示:客户等不及啦,快去回复吧~",
                    ]
                );

                // 更新提醒模板状态
                Admins::table('wolive_queue')
                    ->where('business_id', $arr['business_id'])
                    ->where('visiter_id', $arr['visiter_id'])
                    ->update(['remind_tpl'=>1]);
            }

			// // 调用AI API进行智能回复
			// if ($this->ai_config['enable']) {
			// 	// 调用AI API获取回复内容
			// 	$reply = $this->callAiApi($arr['content'], $arr['visiter_id'], $arr['business_id'], $service_id);
			// }

			if ($this->dify_ai_config['enable']) {
				// 调用AI API获取回复内容
				$reply = $this->difyAiApi($arr['content'], $arr['visiter_id'], $arr['business_id'], $service_id);
			}

            // 准备成功响应
            $data = [
                'code' => 0,
                'msg' => 'success',
                'data' => [
                    'getui' => isset($getui_ret) ? $getui_ret : (isset($getui_e) ? $getui_e : '')
                ]
            ];

            // 以适当的格式返回响应
            if (isset($arr['debug'])) {
                return json_encode($data);
            } else {
                return $data;
            }

        } catch (\Exception $e) {
            // 处理异常并返回错误消息
            $error = $e->getMessage();
            $data = [
                'code' => 0,
                'msg' => $error,
                'data' => [
                    'getui' => isset($getui_ret) ? $getui_ret : (isset($getui_e) ? $getui_e : '')
                ]
            ];
            return $data;
        }
    }

	// 腾讯微搭AI调用方法,添加错误处理和缓存
	public function callAiApi($message, $visiter_id, $business_id, $service_id) {
		// 获取最近的聊天记录(最多获取20条)
		$history = Db::table('wolive_chats')
			->where([
				'visiter_id' => $visiter_id,
				'business_id' => $business_id
			])
			->where('type', 'in', [1,2])
			->order('timestamp desc')
			->limit(20)
			->select();

		// 按时间正序排列
		$history = array_reverse($history);

		// 组装历史对话记录
		$formatted_history = [];
		foreach($history as $chat) {
			$role = $chat['direction'] == 'to_service' ? 'user' : 'assistant';
			$formatted_history[] = [
				'role' => $role,
				'content' => strip_tags($chat['content']) // 去除HTML标签
			];
		}

		// 构造请求数据
		$data = [
			'msg' => $message,
			'history' => $formatted_history,
			"searchEnable" =>  true,
			"conversationId" => $visiter_id
		];
		$data = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

		$headers = [
			'Content-Type: application/json',
			'Authorization: Bearer ' . $this->ai_config['token']
		];

		// 初始化pusher
		$pusher = new Pusher(
			app_key,
			app_secret,
			app_id,
			['encrypted' => false],
			ahost,
			aport
		);


		$ch = curl_init();

		// 在调用 curl 之前先定义存储最终内容的变量
		$final_content = '';

		// 定义一个时间戳变量,来区分每一个流式响应数据
		$timestamp_new = time();

		// 设置CURL选项
		curl_setopt_array($ch, [
			CURLOPT_URL => $this->ai_config['api_url'],
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_ENCODING => '',
			CURLOPT_MAXREDIRS => 10,
			CURLOPT_TIMEOUT => 0,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
			CURLOPT_CUSTOMREQUEST => 'POST',
			CURLOPT_POSTFIELDS => $data,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_SSL_VERIFYPEER => false,
			CURLOPT_SSL_VERIFYHOST => false,
			// 定义 CURL 的写入回调函数,用于处理流式响应数据
			// 参数说明:$ch是curl句柄, $data是接收到的数据片段
			// use 引用了外部变量 pusher(推送实例)、访客ID、企业ID、客服ID和请求数组
			CURLOPT_WRITEFUNCTION => function($ch, $data) use (&$pusher, &$final_content, &$timestamp_new, $visiter_id, $business_id, $service_id) {
				// 将接收到的数据按换行符分割成行
				$lines = explode("\n", $data);
				// print_r($lines);
				// 遍历每一行数据
				foreach ($lines as $line) {
					// 检查是否是SSE数据行(以"data: "开头)
					if (strpos($line, 'data: ') === 0) {
						// 提取JSON数据(去掉"data: "前缀)
						$jsonData = substr($line, 6);
						// print_r($jsonData);
						// 如果收到结束标记[DONE],跳过处理
						if ($jsonData === '[DONE]') {
							continue;
						}

						// 解析JSON数据
						$response = json_decode($jsonData, true);
						// print_r($response);
						// 检查响应是否包含文本内容
						// 确保response存在且类型为text且内容不为空
						if ($response && isset($response['type']) && $response['type'] == 'text' && !empty($response['content'])) {
							// 去除特殊符号后再累积AI返回的内容
							$cleaned_content = preg_replace('/[\*\#]+/', '', $response['content']);
							$final_content .= $cleaned_content;

							// 构建机器人回复数据结构
							$robot_arr = [
								'visiter_id' => $visiter_id,     // 访客ID
								'content' => $cleaned_content, // AI回复内容
								'unstr' => md5(uniqid()),         // 生成唯一标识
								'business_id' => $business_id,    // 企业ID
								'service_id' => $service_id,      // 客服ID
								'direction' => 'to_visiter',      // 消息方向(发送给访客)
								'timestamp' => $timestamp_new,    // 时间戳
								'type' => 2,                      // 消息类型(2表示机器人消息)
								'avatar' => '/assets/images/index/ai_service.png' // AI头像
							];

							// 生成推送通道标识(访客ID和企业ID的组合)
							$channel = bin2hex($visiter_id . '/' . $business_id);

							// 通过pusher推送消息给访客
							$pusher->trigger("cu" . $channel, 'my-event', ['message' => $robot_arr]);
						}
					}
				}
				// 返回处理的数据长度,这是CURL要求的
				return strlen($data);
			}
		]);

		// 执行请求并获取响应
		$response = curl_exec($ch);
		curl_close($ch);

		// 请求完成后,将完整对话保存到数据库
		if (!empty($final_content)) {
			$robot_arr = [
				'visiter_id' => $visiter_id,
				'content' => $final_content,  // 使用累积的完整内容
				'unstr' => md5(uniqid()),
				'business_id' => $business_id,
				'service_id' => $service_id,
				'direction' => 'to_visiter',
				'timestamp' => $timestamp_new + 5, // 减去5秒以匹配原始时间戳
				'type' => 2
			];

			// 保存到数据库
			$cid = Db::table('wolive_chats')->insertGetId($robot_arr);

			return 1;
		}
		// 如果没有内容返回,可以选择返回默认回复或错误信息
		return 0;
	}

	// Dify AI调用方法
	public function difyAiApi($message, $visiter_id, $business_id, $service_id) {
		// 获取最近的AI对话记录的conversation_id
		$conversation_id = Db::table('wolive_chats')
			->where([
				'visiter_id' => $visiter_id,
				'business_id' => $business_id,
				'type' => 2,
			])
			->order('timestamp desc')
			->limit(1)
			->value('conversation_id');

		// 构造请求数据
		$data = [
			'query' => $message,
			'inputs' =>[
				'sys.query' => $message,
			],
			'response_mode' => 'streaming',
			'user' => $visiter_id,
			'conversation_id' => $conversation_id,
		];

		$data = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

		$headers = [
			'Content-Type: application/json',
			'Authorization: Bearer ' . $this->dify_ai_config['token'],
			'Accept: text/event-stream' // 添加SSE header
		];

		// 初始化pusher
		$pusher = new Pusher(
			app_key,
			app_secret,
			app_id,
			['encrypted' => false],
			ahost,
			aport
		);

		$ch = curl_init();

		// 存储完整内容
		$final_content = '';
		$timestamp_new = time();
		$buffer = "";

		// 设置CURL选项
		curl_setopt_array($ch, [
			CURLOPT_URL => $this->dify_ai_config['api_url'],
			CURLOPT_POST => true,
			CURLOPT_POSTFIELDS => $data,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_RETURNTRANSFER => false, // 改为false以支持流式传输
			CURLOPT_HEADER => false,
			CURLOPT_SSL_VERIFYPEER => false,
			CURLOPT_SSL_VERIFYHOST => false,
			CURLOPT_WRITEFUNCTION => function($ch, $data) use (&$pusher, &$final_content, &$buffer, $timestamp_new, $visiter_id, $business_id, $service_id, &$conversation_id) {
				// 将新数据添加到缓冲区
				$buffer .= $data;

				// 检查是否有完整的SSE消息
				while (($pos = strpos($buffer, "\n\n")) !== false) {
					// 提取一条完整消息
					$message = substr($buffer, 0, $pos);
					$buffer = substr($buffer, $pos + 2);

					// 处理消息行
					$lines = explode("\n", $message);
					foreach ($lines as $line) {
						if (strpos($line, 'data: ') === 0) {
							$jsonData = substr($line, 6);

							// 跳过结束标记
							if ($jsonData === '[DONE]') {
								continue;
							}

							// 解析JSON数据
							$response = json_decode($jsonData, true);

							if ($response && isset($response['answer'])) {
								// 清理并累积内容
								$cleaned_content = preg_replace('/[\*\#]+/', '', $response['answer']);
								$final_content .= $cleaned_content;

								// 获取大模型返回的conversation_id
								$conversation_id = isset($response['conversation_id']) ? $response['conversation_id'] : '';

								// 构建推送消息
								$robot_arr = [
									'visiter_id' => $visiter_id,
									'content' => $cleaned_content,
									'unstr' => md5(uniqid()),
									'business_id' => $business_id,
									'service_id' => $service_id,
									'direction' => 'to_visiter',
									'timestamp' => $timestamp_new,
									'type' => 2,
									'avatar' => '/assets/images/index/ai_service.png'
								];

								// 生成推送通道
								$channel = bin2hex($visiter_id . '/' . $business_id);

								// 推送消息
								$pusher->trigger("cu" . $channel, 'my-event', ['message' => $robot_arr]);
							}
						}
					}
				}
				return strlen($data);
			}
		]);

		// 执行请求
		curl_exec($ch);
		$error = curl_error($ch);
		curl_close($ch);

		// 保存完整对话到数据库
		if (!empty($final_content)) {
			$robot_arr = [
				'visiter_id' => $visiter_id,
				'content' => $final_content,
				'unstr' => md5(uniqid()),
				'business_id' => $business_id,
				'service_id' => $service_id,
				'direction' => 'to_visiter',
				'timestamp' => $timestamp_new + 5, // 减去5秒以匹配原始时间戳
				'conversation_id' => $conversation_id,
				'type' => 2
			];

			// 保存到数据库
			$cid = Db::table('wolive_chats')->insertGetId($robot_arr);
			return 1;
		}

		return 0;
	}


    public function isTrans($text,$to,$business_id){
        if($to == 'cn') return $text;
        if(strpos($text, '<img') !== false) return $text;
        if(strpos($text, '<a') !== false) return $text;
        if(strpos($text, '<video') !== false) return $text;
        if(strpos($text, '<audio') !== false) return $text;
        if(strpos($text, '<p') !== false) return $text;
        $business = Db::table('wolive_business')->where(['id'=>$business_id])->field("bd_trans_appid,bd_trans_secret,auto_trans,trans_type,google_trans_key")->find();
        if($business['auto_trans']){
            if($business['bd_trans_appid']&&$business['bd_trans_secret']&&$business['trans_type']==0){
                $to = config('lang_trans')[$to];
                $salt = time();
                $sign = md5($business['bd_trans_appid'].$text.$salt.$business['bd_trans_secret']);
                $query = http_build_query([
                    "q" => $text,
                    "from" => 'auto',
                    "to" => $to,
                    "appid" => $business['bd_trans_appid'],
                    "salt" => $salt,
                    "sign" => $sign,
                ]);
                try{
                    $res = file_get_contents("http://api.fanyi.baidu.com/api/trans/vip/translate?$query");
                    $res = json_decode($res,true);
                    if(!isset($res['error_code'])&&isset($res['trans_result'][0]['dst'])){
                        return $res['trans_result'][0]['dst'];
                    }else{
                        return $text;
                    }
                }catch (Exception $e) {
                    return $text;
                }
            }
            if($business['trans_type']){
                $to = config('lang_trans_g')[$to];
                $stream_opts = [
                    "ssl" => [
                        "verify_peer"=>false,
                        "verify_peer_name"=>false,
                    ]
                ];
                $query = http_build_query([
                    "q" => $text,
                    "target" => $to,
                    "format" => 'text',
                    "key"=> $business['google_trans_key'],
                ]);
                try{
                    $res = file_get_contents("https://translation.googleapis.com/language/translate/v2?$query",false, stream_context_create($stream_opts));
                    $res = json_decode($res,true);
                    if(isset($res['data']['translations'][0]['translatedText'])){
                        return $res['data']['translations'][0]['translatedText'];
                    }else{
                        return $text;
                    }
                }catch (Exception $e) {
                    return $text;
                }
            }
            return $text;
        }else{
            return $text;
        }
    }


    /**
     * 前台寻求客服对话类.
     *
     * @return mixed
     */
    public function notice()
    {

//        $ip = $_SERVER["REMOTE_ADDR"];
        $ip = $this->request->ip();

        $sarr = parse_url(ahost);
        if ($sarr['scheme'] == 'https') {
            $state = true;
        } else {
            $state = false;
        }

        $app_key = app_key;
        $app_secret = app_secret;
        $app_id = app_id;
        $options = array(
            'encrypted' => $state
        );
        $host = ahost;
        $port = aport;

        $pusher = new Pusher(
            $app_key,
            $app_secret,
            $app_id,
            $options,
            $host,
            $port
        );

        $arr = $this->request->post();

        if (!isset($arr['visiter_id'])  || !isset($arr['business_id'])) {

            $returndata = ['code' => 1, 'msg' => $this->lang_array['data_error']];
            return $returndata;
        }

        $arr["visiter_name"] = htmlspecialchars($arr['visiter_name']);
        $arr["business_id"] = htmlspecialchars($arr['business_id']);
        $arr["from_url"] = htmlspecialchars($arr['from_url']);
        $arr["avatar"] = htmlspecialchars($arr['avatar']);
        $arr['visiter_id'] = htmlspecialchars($arr['visiter_id']);
        $arr["channel"] = bin2hex($arr['visiter_id'] . '/' . $arr['business_id']);
        $arr['ip'] = $ip;
        include VENDOR.'phpuseragent/lib/phpUserAgent.php';
        include VENDOR.'phpuseragent/lib/phpUserAgentStringParser.php';
        $ua = new \phpUserAgent();
        $arr['extends'] = json_encode(['browserName'    => $ua->getBrowserNameCn(),
            'browserVersion' => $ua->getBrowserVersion(),
            'os'             => $ua->getOperatingSystemCn(),
            'engine'         => $ua->getEngine()]);

        $business = Admins::table('wolive_business')->where('id', $arr['business_id'])->find();
        Db::table("wolive_visiter")->where("channel", $arr["channel"])->update(["state" => 'online']);
        $visiter_id = $arr['visiter_id'];
        $business_id = $arr['business_id'];
        $special = isset($arr['special']) ? $arr['special']:null;

        $visiter_lang = Db::name('wolive_visiter')->where('visiter_id', $visiter_id)->value('lang');
        if($visiter_lang){
            $lang = $visiter_lang;
        }else{
            $lang = $business['lang'];
            if($business['auto_ip']) $lang = Ip::check_country($ip)?:$business['lang'];
            if(session('user_lang')) $lang = session('user_lang');
        }
        $arr['lang'] = $lang;

        if ($business['state'] == 'close') {
            $returndata = ['code' => 1, 'msg' => $this->lang_array['service_ban']];
            return $returndata;
        }

        if ($business['distribution_rule'] == 'claim') {
            //认领模式

            $visiter = Admins::table('wolive_visiter')->where(['visiter_id' => $visiter_id, 'business_id' => $business_id])->find();

            if ($visiter) {
                //老用户
                $service = Admins::table('wolive_queue')->where(['visiter_id' => $visiter_id, 'business_id' => $business_id])->where('state', 'normal')->find();

                if (!$service) {

                    $data = ['visiter_id' => $visiter_id, 'service_id' => 0, 'business_id' => $business_id, 'groupid' => $arr['groupid']];

                    $qu = Admins::table("wolive_queue")->where(['visiter_id' => $visiter_id, 'business_id' => $business_id, 'service_id' => 0, 'state' => 'normal'])->find();

                    if ($qu) {

                        $queue = Admins::table("wolive_queue")->where('qid', $qu['qid'])->update(['groupid' => $arr['groupid'], 'service_id' => 0]);

                    } else {

                        $queue = Admins::table("wolive_queue")->insert($data);
                    }

                    $num = Admins::table('wolive_queue')->where(['service_id' => 0, 'business_id' => $business_id, 'groupid' => $arr['groupid']])->where('state', 'normal')->count();

                    $class = Admins::table('wolive_group')->where('id', $arr['groupid'])->find();

                    $allnotice = ['msg' => "公告:" . $arr['visiter_name'] . "需要" . $class['groupname'] . "的咨询", 'groupid' => $arr['groupid']];

                    $pusher->trigger("all" . $arr['business_id'], 'on_notice', array('message' => $allnotice));


                    $returndata = ['code' => 2, 'msg' => '等待认领！', 'data' => $num];
                    return $returndata;
                }


                // 替换成最新头像
                $newvisiter = Admins::table('wolive_visiter')->where(['visiter_id' => $visiter_id, 'business_id' => $business_id])->update(array_filter(['avatar' => $arr['avatar'],'visiter_name' => $arr['visiter_name']]));
                // 最后一次服务的客服id
                $service_id = $service['service_id'];


                if ($arr['groupid']) {
                    $service_data = Admins::table("wolive_service")->where('service_id', $service_id)->where('groupid', ['=', 0], ['=', $arr['groupid']], 'or')->find();
                } else {

                    $service_data = Admins::table("wolive_service")->where('service_id', $service_id)->find();

                }

                $queue = Admins::table("wolive_queue")->where('visiter_id', $visiter_id)->where('business_id', $business_id)->update(['groupid' => $arr['groupid']]);

                if ($service_data) {

                    $state = $service_data['state'];

                    if ($state == 'online') {

                        $words = Admins::table('wolive_sentence')->where("lang",$lang)->where("service_id", $service_id)->where('state', 'using')->find();

                        if ($words&&$words['content']) {
                            $service_data['content'] = htmlspecialchars_decode($words['content']);
                        } else {
                            $service_data['content'] = $this->lang_array['hello'];
                        }

                        $returndata = ['code' => 0, 'msg' => 'success', 'data' => $service_data];

                        return $returndata;

                    } else {

                        $returndata = ['code' => 4, 'msg' => $this->lang_array['service_leave'], 'data' => $service_data];
                        return $returndata;
                    }

                } else {
                    //换了分组
                    $qid = $service['qid'];

                    $res = Admins::table('wolive_queue')->where('qid', $qid)->update(['groupid' => $arr['groupid'], 'service_id' => 0, 'state' => 'normal']);


                    $num = Admins::table('wolive_queue')->where(['service_id' => 0, 'business_id' => $business_id, 'groupid' => $arr['groupid']])->where('state', 'normal')->count();

                    $class = Admins::table('wolive_group')->where('id', $arr['groupid'])->find();

                    $allnotice = ['msg' => "公告:" . $arr['visiter_name'] . "需要" . $class['groupname'] . "的咨询", 'groupid' => $arr['groupid']];

                    $pusher->trigger("all" . $arr['business_id'], 'on_notice', array('message' => $allnotice));

                    $returndata = ['code' => 2, 'msg' => '等待认领！', 'data' => $num];
                    return $returndata;
                }

            } else {
                // 新用户
                $arr['state'] = 'offline';
                $data = ['visiter_id' => $visiter_id, 'service_id' => 0, 'business_id' => $business_id, 'groupid' => $arr['groupid']];
                $class = Admins::table('wolive_group')->where('id', $arr['groupid'])->find();


                $qu = Admins::table("wolive_queue")->where(['visiter_id' => $visiter_id, 'business_id' => $business_id, 'service_id' => 0, 'state' => 'normal'])->find();
                if ($qu) {
                    $queue = Admins::table("wolive_queue")->where('qid', $qu['qid'])->update(['groupid' => $arr['groupid'], 'service_id' => 0]);
                } else {
                    $queue = Admins::table("wolive_queue")->insert($data);
                }

                $num = Admins::table('wolive_queue')->where(['service_id' => 0, 'business_id' => $business_id, 'groupid' => $arr['groupid']])->where('state', 'normal')->count();

                $groupid = $arr['groupid'];
                unset($arr['groupid']);
                unset($arr['special']);
                $newvisiter = Admins::table('wolive_visiter')->insert($arr);
                $allnotice = ['msg' => "公告:" . $arr['visiter_name'] . "需要" . $class['groupname'] . "的咨询", 'groupid' => $groupid];

                $pusher->trigger("all" . $arr['business_id'], 'on_notice', array('message' => $allnotice));

                $returndata = ['code' => 2, 'msg' => '等待认领！', 'data' => $num];
                return $returndata;
            }
        } else {
            // 智能分配
            $visiter = Admins::table('wolive_visiter')->where(['visiter_id' => $visiter_id, 'business_id' => $business_id])->find();

            if ($visiter) {
                // 替换成最新头像 'login_times'=> ['exp','login_times+1']
                Admins::table('wolive_visiter')->where(['visiter_id' => $visiter_id, 'business_id' => $business_id])->update(array_filter(['avatar' => $arr['avatar'],'login_times'=>Db::raw('login_times+1'),'visiter_name' => $arr['visiter_name']]));
                // 老用户
                $service = Admins::table('wolive_queue')->where(['visiter_id' => $visiter_id, 'business_id' => $business_id])->find();
                //最后服务id
                $service_id = $service['service_id'];
                $service_data = Admins::table("wolive_service")->field('avatar,business_id,email,open_id,groupid,nick_name,service_id,state')->where('service_id', $service_id)->where('groupid', $arr['groupid'])->find();


                //如果被客服拉黑了
                if ($service['state'] == 'in_black_list') {
                    $service_data = Admins::table("wolive_service")->field('avatar,business_id,email,open_id,groupid,nick_name,service_id,state')->where('service_id', $service_id)->find();
                    $service_data['content'] = $this->lang_array['hello'];
                    unset($service_data['open_id']);
                    $returndata = ['code' => 0, 'msg' => 'success', 'data' => $service_data];
                    return $returndata;
                }

                if ($service_data) {
                    if ($service_data['state'] == 'offline' ) {
                        $serv = Distribute::run($business_id,'online',$arr['groupid']);
                        !empty($serv) && $service_data = $serv;
                    }

                    if (!empty($special)) {
                        $service_data = Service::get(['service_id' => $special,'business_id'=>$arr["business_id"]]);
                        if (empty($service_data)) {
                            $res = ['code' => 1, 'msg' => $this->lang_array['service_empty']];
                            return $res;
                        }
                        unset($service_data['password']);
                    }

                    $data = ['state' => 'normal', 'service_id' => $service_data['service_id'], 'groupid' => $arr['groupid']];
                    $queue = Admins::table('wolive_queue')->where('qid', $service['qid'])->update($data);
                    $words = Admins::table('wolive_sentence')->where("lang",$lang)->where("service_id", $service_data['service_id'])->where('state', 'using')->find();

                    if ($words&&$words['content']) {
                        $service_data['content'] = htmlspecialchars_decode($words['content']);;
                    } else {
                        $service_data['content'] = $this->lang_array['hello'];
                    }
                    unset($service_data['open_id']);
                    $returndata = ['code' => 0, 'msg' => 'success', 'data' => $service_data];
                    return $returndata;

                } else {
                    // 不存在
                    if (!empty($special)) {
                        $service_data = Service::get(['service_id' => $special,'business_id'=>$arr["business_id"]]);
                        if (empty($service_data)) {
                            $res = ['code' => 1, 'msg' => $this->lang_array['service_empty']];
                            return $res;
                        }
                        unset($service_data['password']);
                    } else {
                        $service_data = Distribute::run($business_id,'online',$arr['groupid']);

                        if(!$service_data) {
                            $service_data = Distribute::run($business_id,null,$arr['groupid']);
                        }
                    }

                    if (empty($service_data)) {
                        $res = ['code' => 1, 'msg' => $this->lang_array['group_service_offline'], 'data' => $service_data];
                        return $res;
                    }
                    $gid = $arr['groupid'];

                    $res = Admins::table('wolive_queue')->where(['visiter_id' => $visiter_id, 'business_id' => $business_id, 'state' => 'normal'])->find();


                    if ($res) {

                        $queue = Admins::table("wolive_queue")->where('qid', $res['qid'])->update(['service_id' => $service_data['service_id'], 'groupid' => $arr['groupid']]);


                    } else {
                        $data = ['visiter_id' => $visiter_id, 'service_id' => $service_data['service_id'], 'business_id' => $business_id, 'groupid' => $gid];

                        $queue = Admins::table("wolive_queue")->insert($data);
                    }

                    // 推送游客信息
                    $pusher->trigger("ud" . $service_data['service_id'], 'on_notice', array('message' => $arr));

                    $words = Admins::table('wolive_sentence')->where("lang",$lang)->where("service_id", $service_data['service_id'])->where('state', 'using')->find();

                    if ($words&&$words['content']) {
                        $service_data['content'] = htmlspecialchars_decode($words['content']);;
                    } else {
                        $service_data['content'] = $this->lang_array['hello'];
                    }

                    unset($service_data['open_id']);
                    $returndata = ['code' => 0, 'msg' => 'success', 'data' => $service_data];
                    return $returndata;

                }

            } else {
                // 新用户
                $arr['state'] = 'offline';
                $gid = $arr['groupid'];
                unset($arr['groupid']);
                unset($arr['special']);
                $newvisiter = Admins::table('wolive_visiter')->insert($arr);

                if (!empty($special)) {
                    $service_data = Service::get(['service_id' => $special,'business_id'=>$arr["business_id"]]);
                    if (empty($service_data)) {
                        $res = ['code' => 1, 'msg' => $this->lang_array['service_empty']];
                        return $res;
                    }
                    unset($service_data['password']);
                } else {
                    $service_data = Distribute::run($business_id,'online',$gid);
                    if(!$service_data) {
                        $service_data = Distribute::run($business_id,null,$gid);
                    }
                }

                if (empty($service_data)) {
                    $res = ['code' => 1, 'msg' => $this->lang_array['group_service_offline'], 'data' => $service_data];
                    return $res;
                }

                $data = ['visiter_id' => $visiter_id, 'service_id' => $service_data['service_id'], 'business_id' => $business_id, 'groupid' => $gid];

                $qu = Admins::table("wolive_queue")->where(['visiter_id' => $visiter_id, 'business_id' => $business_id, 'state' => 'normal'])->find();
                if ($qu) {
                    $qu = Admins::table("wolive_queue")->where('qid', $qu['qid'])->update(['groupid' => $gid, 'service_id' => $service_data['service_id']]);
                } else {
                    $queue = Admins::table("wolive_queue")->insert($data);
                }

                // 推送游客信息
                $pusher->trigger("ud" . $service_data['service_id'], 'on_notice', array('message' => $arr));

                $words = Admins::table('wolive_sentence')->where("lang",$lang)->where("service_id", $service_data['service_id'])->where('state', 'using')->find();

                if ($words&&$words['content']) {
                    $service_data['content'] = htmlspecialchars_decode($words['content']);;
                } else {
                    $service_data['content'] = $this->lang_array['hello'];
                }

                Admins::table('wolive_chats')->where(['visiter_id' => $visiter_id, 'service_id' => 0])->where('business_id', $business_id)->update(['service_id' => $service_data['service_id']]);

                $returndata = ['code' => 0, 'msg' => 'success', 'data' => $service_data];

                $wechat = WechatPlatform::get(['business_id'=>$business_id]);
                if($business['template_state'] == 'open'){
                    try {
                        TplService::send($arr["business_id"],$service_data['open_id'],url('weixin/login/callback',['business_id'=>$arr['business_id'],'service_id'=>$service_data['service_id']],true,true),$wechat['visitor_tpl'],[
                            "first"  => "您有新访客！",
                            "keyword1"   => $arr["visiter_name"] ?$arr["visiter_name"]:'游客'.$arr['visiter_id'],
                            "keyword2"  => date('Y-m-d H:i:s',time()),
                            "remark" => $business['business_name']."提示:有新客户啦,快去撩一把~",
                        ]);
                    }catch (\Exception $exception) {
                        Log::error($exception->getMessage());
                    }
                }
                unset($service_data['open_id']);
                return $returndata;
            }
        }
    }

    /**
     * 图片上传.
     *
     * @return [type] [description]
     */
    public function upload()
    {

        $sarr = parse_url(ahost);
        if ($sarr['scheme'] == 'https') {
            $state = true;
        } else {
            $state = false;
        }

        $app_key = app_key;
        $app_secret = app_secret;
        $app_id = app_id;
        $options = array(
            'encrypted' => $state
        );
        $host = ahost;
        $port = aport;

        $pusher = new Pusher(
            $app_key,
            $app_secret,
            $app_id,
            $options,
            $host,
            $port
        );

        $post = $_POST;


        $service = Admins::table('wolive_queue')->where('business_id', $post['business_id'])->where('visiter_id', $post['visiter_id'])->where('state', 'normal')->find();

        if ($service['service_id'] != $post['service_id']) {

            $returndata = ['code' => 1, 'msg' => $this->lang_array['session_close']];
            return $returndata;
        }

        $service_id = $service['service_id'];
        $post["timestamp"] = time();
        $post['service_id'] = $service_id;

        try {
            Storage::$variable = 'upload';
            $url = Storage::put();
            $html = '<img  src="' . $url['url'] . '" />';
            $post['content'] = $html;
            $pusher->trigger('kefu' . $service_id, 'cu-event', array('message' => $post));
            $post['direction'] = 'to_service';
            unset($post['avatar']);
            unset($post['record']);
            $res = Admins::table('wolive_chats')->insert($post);
            $data = [
                "code" => 0,
                "msg" => "",
                "data" => $html
            ];
            return $data;
        } catch (StorageException $exception) {
            $data = ['code'=> -1,'msg'=>$exception->getMessage(),'data'=>''];
        } catch (\Exception $e) {
            $data = ['code'=> -1,'msg'=>$this->lang_array['save_file_error']];
        }
        return $data;
    }

    public function uploadLocation(){
        $post = $_POST;
        $ak = Db::name('wolive_business')->where(['id'=>$post['business_id']])->value('bd_location_ak');
        if(empty($ak)) return ['code' => 1, 'msg' => $this->lang_array['seek_failed']];
        $query = http_build_query(["ak" => $ak,"output" => 'json',"language" => 'local',"location" => $post['location'],]);
        try{
            $res = file_get_contents("https://api.map.baidu.com/reverse_geocoding/v3/?$query");
            $res = json_decode($res,true);
            if($res['status'] == 0){
                $service = Admins::table('wolive_queue')->where('business_id', $post['business_id'])->where('visiter_id', $post['visiter_id'])->where('state', 'normal')->find();
                if ($service['service_id'] != $post['service_id']) return ['code' => 1, 'msg' => $this->lang_array['session_close']];
                $sarr = parse_url(ahost);
                $state = ($sarr['scheme'] == 'https')?true:false;
                $app_key = app_key;
                $app_secret = app_secret;
                $app_id = app_id;
                $options = array('encrypted' => $state);
                $host = ahost;
                $port = aport;
                $pusher = new Pusher($app_key,$app_secret,$app_id,$options,$host,$port);
                $html = '<a href="http://api.map.baidu.com/geocoder?location='.$res['result']['location']['lat'].','.$res['result']['location']['lng'].'&output=html&src=webapp.baidu.openAPIdemo" style="display: block;" target="_blank"><p style="margin-bottom: 10px">'.$res['result']['formatted_address'].'</p><img src="/assets/images/admin/B/map.png"/></a>';
                $post["timestamp"] = time();
                $post['service_id'] = $service['service_id'];
                $post['content'] = $html;
                $pusher->trigger('kefu' . $service['service_id'], 'cu-event', array('message' => $post));
                $post['direction'] = 'to_service';
                $chatModel = new Chats();
                $chatModel->allowField(true)->save($post);
                return $data = ["code" => 0,"msg" => "","data" => $res['result']['formatted_address']];
            }else{
                return ['code' => 1, 'msg' => $this->lang_array['seek_failed']];
            }
        }catch (Exception $e) {
            return ['code' => 1, 'msg' => $this->lang_array['seek_failed']];
        }
    }

    /**
     * 文件上传.
     *
     * @return [type] [description]
     */
    public function uploadfile()
    {

        $sarr = parse_url(ahost);
        if ($sarr['scheme'] == 'https') {
            $state = true;
        } else {
            $state = false;
        }
        $app_key = app_key;
        $app_secret = app_secret;
        $app_id = app_id;
        $options = array(
            'encrypted' => $state
        );
        $host = ahost;
        $port = aport;

        $pusher = new Pusher(
            $app_key,
            $app_secret,
            $app_id,
            $options,
            $host,
            $port
        );

        $post = $_POST;
        $service = Admins::table('wolive_queue')->where('business_id', $post['business_id'])->where('visiter_id', $post['visiter_id'])->where('state', 'normal')->find();

        if ($service['service_id'] != $post['service_id']) {

            $returndata = ['code' => 1, 'msg' => $this->lang_array['session_close']];
            return $returndata;
        }

        $service_id = $service['service_id'];

        $post["timestamp"] = time();
        $post['service_id'] = $service_id;

        $name = $_FILES["folder"]["name"];

        try {
            Storage::$variable = 'folder';
            $url = Storage::put();
            $html = "<div><a href='" . $url['url'] . "' style='display: inline-block;text-align: center;min-width: 70px;text-decoration: none;' download='" . $name . "'><i class='layui-icon' style='font-size: 60px;'>&#xe61e;</i><br>" . $name . "</a></div>";
            if(strpos($url['url'], '.mp4') !== false) $html = "<video src='{$url['url']}' controls='controls' style='width: 100%'>ERROR</video>";
            $post['content'] = $html;
            $pusher->trigger('kefu' . $service_id, 'cu-event', array('message' => $post));
            unset($post['avatar']);
            unset($post['record']);
            $post['direction'] = 'to_service';
            $res = Admins::table('wolive_chats')->insert($post);

            $data = [
                "code" => 0,
                "msg" => "",
                "data" => $url['url']
            ];

            return $data;
        } catch (StorageException $exception) {
            $data = ['code'=> -1,'msg'=>$exception->getMessage(),'data'=>''];
        } catch (\Exception $e) {
            $data = ['code'=> -1,'msg'=>$this->lang_array['save_file_error']];
        }
        return $data;

    }


    /**
     * 获取最近对话信息.
     *
     * @return string
     */
    public function chatdata()
    {

        $post = $this->request->post();
        $vid = $post['vid'];
        $service_id = $post['service_id'];

        if ($post["hid"] == '') {

            $data = Admins::table('wolive_chats')->where(['service_id' => $service_id, 'visiter_id' => $vid, 'business_id' => $post['business_id']])->order('timestamp desc,cid asc')->limit(10)->select();

            $vdata = Admins::table('wolive_visiter')->where('visiter_id', $vid)->find();
            $sdata = Admins::table('wolive_service')->where('service_id', $service_id)->find();
            foreach ($data as $v) {

                if ($v['direction'] == 'to_service') {

                    $v['avatar'] = $vdata['avatar'];
                } else {

                    $v['avatar'] = $sdata?$sdata['avatar']:'/assets/images/index/ai_service.png';
                }

            }
            reset($data);
        } else {
            $data = Admins::table('wolive_chats')->where(['service_id' => $service_id, 'visiter_id' => $vid, 'business_id' => $post['business_id']])->where('cid', '<', $post['hid'])->order('timestamp desc,cid asc')->limit(10)->select();
            $vdata = Admins::table('wolive_visiter')->where('visiter_id', $vid)->find();
            $sdata = Admins::table('wolive_service')->where('service_id', $service_id)->find();

            foreach ($data as $v) {
                if ($v['direction'] == 'to_service') {
                    $v['avatar'] = $vdata['avatar'];
                } else {
                    $v['avatar'] = $sdata?$sdata['avatar']:'/assets/images/index/ai_service.png';
                }
            }
            reset($data);
        }

        $result = array_reverse($data);

        $data = ['code' => 0, 'data' => $result];
        return $data;
    }


    /**
     * 删除访客信息.
     *
     * @return boolAdmins
     */
    public function qdelete()
    {

        $post = $this->request->post();
        $result = Admins::table('wolive_queue')->where(['visiter_id' => $post['visiter_id'], 'business_id' => $post['business_id']])->delete();
        if ($result) {
            return true;
        } else {
            return false;
        }
    }


    /**
     *
     * @return string
     */
    public function apply()
    {
        $post = $this->request->post();

        $visiter = Admins::table('wolive_service')->where('service_id', $post['id'])->find();

        $queue = Admins::table('wolive_queue')->where(['visiter_id' => $post['visiter_id'], 'service_id' => $post['id']])->where('business_id', $post['business_id'])->update(['state' => 'normal']);


        $type = $visiter['state'];

        if ($type == 'offline') {

            $data = ['code' => 1, 'msg' => $this->lang_array['offline']];

            return $data;
        }

        $sarr = parse_url(ahost);
        if ($sarr['scheme'] == 'https') {
            $state = true;
        } else {
            $state = false;
        }

        $app_key = app_key;
        $app_secret = app_secret;
        $app_id = app_id;
        $options = array(
            'encrypted' => $state
        );
        $host = ahost;
        $port = aport;

        $pusher = new Pusher(
            $app_key,
            $app_secret,
            $app_id,
            $options,
            $host,
            $port
        );
        $pusher->trigger("kefu" . $post['id'], "video", array("message" => "申请视频连接", "channel" => $post['channel'], "avatar" => $post['avatar'], 'username' => $post['name'], "cid" => $post['cha']));

        $data = ['code' => 0, 'msg' => 'success'];

        return $data;

    }

    /**
     *
     * [refuse description]
     * @return [type] [description]
     */
    public function refuse()
    {
        $post = $this->request->post();

        $sarr = parse_url(ahost);
        if ($sarr['scheme'] == 'https') {
            $state = true;
        } else {
            $state = false;
        }

        $app_key = app_key;
        $app_secret = app_secret;
        $app_id = app_id;
        $options = array(
            'encrypted' => $state
        );
        $host = ahost;
        $port = aport;

        $pusher = new Pusher(
            $app_key,
            $app_secret,
            $app_id,
            $options,
            $host,
            $port
        );

        $pusher->trigger("kefu" . $post['id'], "video-refuse", array("message" => "对方拒绝视频连接！"));
    }

    /**
     * [getquestion description]
     * @return [type] [description]
     */
    public function getquestion()
    {
        $post = $this->request->post();
        $business_id = $post['business_id'];

		// 获取访客语言
        $visiter_lang = Db::name('wolive_visiter')->where('visiter_id', $post['visiter_id'])->value('lang');
        if($visiter_lang){
            $lang = $visiter_lang;
        }else{
            $lang = Db::name('wolive_business')->where('id', $business_id)->value('lang');
            if(session('user_lang')) $lang = session('user_lang');
        }

		// 如果传入了pid参数,说明是获取二级分类(具体问答)
		if(isset($post['pid']) && $post['pid'] > 0) {
			$result = Admins::table('wolive_question')
				->where([
					'business_id' => $business_id,
					'lang' => $lang,
					'status' => 1,
					'pid' => $post['pid'] // 根据父ID查询
				])
				->order('sort desc')
				->select();

			if($result) {
				return ['code' => 0, 'msg' => 'success', 'data' => $result, 'type' => 'questions'];
			}
			return ['code' => 1, 'msg' => '没有找到相关问题'];
		}

		// 默认获取一级分类(pid=0的记录)
		$result = Admins::table('wolive_question')
			->where([
				'business_id' => $business_id,
				'lang' => $lang,
				'status' => 1,
				'pid' => 0  // 查询一级分类
			])
			->order('sort desc')
			->select();

		$business = Business::get($business_id);

		if($result) {
			return [
				'code' => 0,
				'msg' => 'success',
				'data' => $result,
				'type' => 'categories', // 标记这是分类数据
				'logo' => $business['logo']
			];
		}

		return ['code' => 1, 'msg' => '没有找到分类'];

        // $result = Admins::table('wolive_question')
        //     ->where('business_id', $business_id)
        //     ->where('lang', $lang)
        //     ->where('status','eq', 1)
        //     ->order('sort desc')
        //     ->select();
        // $business = Business::get($business_id);
        // $keyword = Admins::table('wolive_question')
        //     ->where('business_id', $business_id)
        //     ->where('lang', $lang)
        //     ->where('status','eq', 1)
        //     ->where('keyword','neq','')
        //     ->count();
        // if ($result) {
        //     $arr = ['code' => 0, 'msg' => 'success', 'data' => $result,'keyword'=>$keyword,'logo'=>$business['logo']];
        //     return $arr;
        // }
    }

    /**
     *
     * [getanswer description]
     * @return [type] [description]
     */
	public function getanswer()
	{
		$post = $this->request->post();
		$qid = $post['qid'];
		$service_id = isset($post['service_id']) ? $post['service_id']: 0 ;
		$service = Service::get($service_id);
		$visiter_id = isset($post['visiter_id']) ? $post['visiter_id']: 0 ;

		// 获取问题详情
		$result = Admins::table('wolive_question')->where('qid', $qid)->find();

		if ($result) {
			// 配置 Pusher
			$sarr = parse_url(ahost);
			$state = ($sarr['scheme'] == 'https') ? true : false;

			$app_key = app_key;
			$app_secret = app_secret;
			$app_id = app_id;
			$options = array(
				'encrypted' => $state
			);
			$host = ahost;
			$port = aport;

			$pusher = new Pusher(
				$app_key,
				$app_secret,
				$app_id,
				$options,
				$host,
				$port
			);

			// 准备消息数据
			$baseArr = [
				'visiter_id' => $visiter_id,
				'business_id' => $result['business_id'],
				'service_id' => $service_id,
				'timestamp' => time(),
			];

			// 如果是分类项,只返回分类下的问题列表
			if($result['pid'] == 0) {
				// 获取该分类下的问题列表
				$questions = Admins::table('wolive_question')
					->where([
						'pid' => $result['qid'],
						'business_id' => $result['business_id'],
						'status' => 1
					])
					->order('sort desc')
					->select();

				// 组装HTML
				$html = "<p>".$result['question']."</p>";
				foreach($questions as $question) {
					$html .= sprintf(
						'<div class="question" onclick="getanswer(%d,`%s`,`%s`)">%s</div>',
						$question['qid'],  // 问题ID
						$question['question'], // 问题标题
						$visiter_id,  // 访客ID
						$question['question']  // 显示的问题文本
					);
				}

				// 返回数据
				$arr['visiter_id'] = $visiter_id;
				$arr['business_id'] = $result['business_id'];
				$arr['service_id'] = $service_id;
				$arr["timestamp"] = time();
				$arr["content"] = $result['question'];
				$arr['direction'] = 'to_service';
				$data1 = $arr;
				$pusher->trigger('kefu' .  $service_id, 'cu-event', array('message' => $arr));
				if ($qid == 19){
					$arr["content"] = $questions[0]['answer'];
				}else{
					$arr["content"] = $html;
				}

				$arr['direction'] = 'to_visiter';
				$arr["timestamp"] = time()+1; // 回答时间比提问晚1秒
				$channel = bin2hex($arr['visiter_id'] . '/' . $arr['business_id']);
				Admins::table('wolive_chats')->insert($data1);
				Admins::table('wolive_chats')->insert($arr);

				// 设置头像和提示
				$arr['avatar'] = $service['avatar']?:'/assets/images/index/ai_service.png';
				$arr['tip'] = '';

				// 推送消息到访客频道
				$pusher->trigger("cu" . $channel, 'my-event', array('message' => $arr));

				// 返回问题列表
				if($questions) {
					return ['code' => 0, 'msg' => 'success', 'data' => $result, 'type' => 'questions'];
				}
				return ['code' => 1, 'msg' => '该分类下暂无问题'];
			}

			// 返回数据
			$arr['visiter_id'] = $visiter_id;
			$arr['business_id'] = $result['business_id'];
			$arr['service_id'] = $service_id;
			$arr["timestamp"] = time();
			$arr["content"] = $result['question'];
			$arr['direction'] = 'to_service';
			$data1 = $arr;
			$pusher->trigger('kefu' .  $service_id, 'cu-event', array('message' => $arr));
			$arr["content"] = $result['answer'];
			$arr['direction'] = 'to_visiter';
			$arr["timestamp"] = time()+1; // 回答时间比提问晚1秒
			$channel = bin2hex($arr['visiter_id'] . '/' . $arr['business_id']);
			Admins::table('wolive_chats')->insert($data1);
			Admins::table('wolive_chats')->insert($arr);

			// 设置头像和提示
			$arr['avatar'] = $service['avatar']?:'/assets/images/index/ai_service.png';
			$arr['tip'] = '';

			// 推送消息到访客频道
			$pusher->trigger("cu" . $channel, 'my-event', array('message' => $arr));

			return ['code' => 0, 'msg' => 'success', 'data' => $result, 'type' => 'questions'];
		} else {
			$arr = ['code' => 1, 'msg' => $this->lang_array['question_delete']];
			return $arr;
		}
	}

    /**
     *
     * [groupNum description]
     * @return [type] [description]
     */
    public function groupNum()
    {
        $num = Admins::table('wolive_group')->count();
        return $num;
    }

    /**
     * [getchangekefu description]
     * @return [type] [description]
     */
    public function getchangekefu()
    {
        $post = $this->request->post();

        $res = Admins::table('wolive_queue')->where('visiter_id', $post['visiter_id'])->where('business_id', $post['business_id'])->update(['service_id' => 0]);

        return $arr = ['code' => 0, 'msg' => 'success'];

    }

    /**
     *
     * [gettablist description]
     * @return [type] [description]
     */
    public function gettablist()
    {
        $post = $this->request->post();
        $business_id = $post['business_id'];
        $result = Admins::table('wolive_tablist')->where('business_id', $business_id)->select();

        $arr = ['code' => 0, 'msg' => 'success', 'data' => $result];

        return $arr;
    }


    /**
     *
     * [uploadimg description]
     * @return [type] [description]
     */
    public function uploadimg()
    {

        $file = $this->request->file("editormd-image-file");
        $name = $_FILES["editormd-image-file"]["name"];
        $ext  = substr( $name, strrpos( $name, '.' ) + 1);
        $formats  = array('gif', 'jpg', 'jpeg', 'png', 'bmp', 'webp'
        );
        if(!in_array($ext, $formats)){
            $error = $this->lang_array['ext_error'];

            $data = [
                "code" => -1,
                "msg" => $error,
                "data" => ""
            ];
            $json = json_encode($data);
            return $json;
        }
        $uploaded_tmp  = $_FILES["editormd-image-file"]['tmp_name'];
        if(!getimagesize($uploaded_tmp)){
            $error = $this->lang_array['illegal_img_error'];
            $data = [
                "code" => -1,
                "msg" => $error,
                "data" => ""
            ];
            $json = json_encode($data);
            return $json;
        }
        if ($file) {
            $newpaths = ROOT_PATH . "/public/upload/files/";
            $info = $file->move($newpaths, time());
            if ($info) {
                $imgname = $info->getFilename();

                $imgpath = $this->base_root."/upload/files/" . $imgname;

                $data = [
                    "success" => 1,
                    "msg" => "success",
                    "url" => $imgpath
                ];

                return json_encode($data);
            }
        }
    }

    /**
     *
     * [uploadVoice description]
     * @return [type] [description]
     */
    public function uploadVoice()
    {

        $http_type = ((isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] == 'on') || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] == 'https')) ? 'https://' : 'http://';
        $file = $this->request->file('file');

        if ($file) {
            $newpath = ROOT_PATH . "/public/assets/upload/voices/";
            $info = $file->move($newpath, time() . ".wav");

            if ($info) {

                $imgname = $info->getFilename();
                $imgpath = $this->base_root. "/assets/upload/voices/" . $imgname;
                $arr = [
                    'data' => [
                        'src' => $imgpath
                    ]
                ];

                return json_encode($arr);
            } else {

                return false;
            }
        }
    }


    /**
     *
     * [getwaitnum description]
     * @return [type] [description]
     */

    public function getwaitnum()
    {

        $post = $_POST;

        if ($post['groupid'] == 0) {
            $count = Admins::table('wolive_queue')->where(['business_id' => $post['business_id'], 'state' => 'normal', 'service_id' => 0])->count();
        } else {
            $count = Admins::table('wolive_queue')->where(['business_id' => $post['business_id'], 'state' => 'normal', 'service_id' => 0, 'groupid' => $post['groupid']])->count();
        }
        return $count;
    }

    public function comment()
    {
        $post = $this->request->post();
        $visiter = Visiter::get(['visiter_id'=>$post['visiter_id'],'business_id'=>$post['business_id']]);
        if (empty($visiter)) {
            return json([
                'code' => 1,
                'msg' => $this->lang_array['evaluate_error'],
            ]);
        }

        $service = Service::get(['service_id'=>$post['service_id']]);
        if (empty($service)) {
            return json([
                'code' => 1,
                'msg' => $this->lang_array['evaluate_error'],
            ]);
        }
        $post['scores'] = $this->request->post('scores',[],null);
        $data = json_decode($post['scores'],true);
        if (!is_array($data)) {
            return json([
                'code' => 1,
                'msg' => $this->lang_array['evaluate_error'],
            ]);
        }

        foreach ($data as $v) {
            if ($v['score'] == 0) {
                return json([
                    'code' => 1,
                    'msg' => $this->lang_array['evaluate_score']."{$v['title']}",
                ]);
            }
        }

        $res =  Comment::create([
            'business_id'=>$post['business_id'],
            'service_id'=> $service['service_id'],
            'group_id' => $service['groupid'],
            'visiter_id'=>$visiter['visiter_id'],
            'visiter_name'=>$visiter['visiter_name'],
            'word_comment'=>$post['comment'],
        ]);

        $model = new CommentDetail();
        foreach ($data as &$v) {
            $v['comment_id'] = $res['id'];
        }
        unset($v);
        $model->insertAll($data);

        if ($res !== false) {
            return json([
                'code' => 0,
                'msg' => $this->lang_array['evaluate_thk'],
            ]);
        } else {
            return json([
                'code' => 1,
                'msg' => $this->lang_array['evaluate_error'],
            ]);
        }
    }

    public function info()
    {
        $post = $this->request->post();
        $visiter = Visiter::get(['visiter_id'=>$post['visiter_id'],'business_id'=>$post['business_id']]);
        $rest = RestSetting::get(['business_id'=>$post['business_id']]);
        if (empty($visiter)) {
            return  [
                'code'=>1,
                'msg'=> 'error',
            ];
        }

        $post['name'] = $this->request->post('name','');
        $post['tel'] = $this->request->post('tel','');

        $rule = '^1(3|4|5|7|8)[0-9]\d{8}$^';
        $result = preg_match($rule, $post['tel']);

        if ($rest['tel_state'] == 'open') {
            if (!$result) {
                return  [
                    'code'=>1,
                    'msg'=> $this->lang_array['mobile_error'],
                ];
            }
        }

        if ($rest['name_state'] == 'open') {
            if (empty($post['name'])) {
                return  [
                    'code'=>1,
                    'msg'=> $this->lang_array['name_error'],
                ];
            }
        }

        $res = $visiter->save(['name'=>$post['name'],'tel'=>$post['tel'],'msg_time'=>date('Y-m-d H:i:s',time())]);
        if ($res !== false) {
            return json([
                'code' => 0,
                'msg' => $this->lang_array['save_ok'],
            ]);
        } else {
            return json([
                'code' => 1,
                'msg' => $this->lang_array['save_error'],
            ]);
        }
    }
}
