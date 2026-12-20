<?php


namespace app\service\controller;

use app\service\model\Question;
use think\Db;

/**
 *
 * 后台页面控制器.
 */
class Questions extends Base
{

    public function index()
    {
		if ($this->request->isAjax()) {
			// 如果是获取分类列表的请求
			$type = $this->request->get('type');
			if($type == 'category') {
				// 获取一级分类
				$categories = Question::where(['pid' => 0])
					->order('sort', 'asc')
					->field('qid, question as title')
					->select();
				return ['code' => 0, 'data' => $categories];
			}

			// 获取问题列表,增加pid条件查询
			$pid = $this->request->get('pid', '');
			if($pid !== '') {
				return Question::getList(['pid' => $pid]);
			}
			return Question::getList();
		}
        return $this->fetch();
    }

    /**
     * @return mixed
     * @throws \think\exception\DbException
     */
    public function edit()
    {
        if ($this->request->isAjax()) {
            $post = $this->request->post();
            $post['answer']=$this->request->post('answer','','\app\Common::clearXSS');
            // if (mb_strlen($post['keyword'],'UTF8') > 8) $this->error('关键词不能大于8个字！');
            $sort = $this->request->post('sort/d',0);
            if (!is_int($sort)) $this->error('排序字段必须是整数！');
            $status = $this->request->post('status/d',0);
            if (!is_int($status)) $this->error('是否显示字段非法！');

			// 验证pid是否存在且为分类
			if(!empty($post['pid'])) {
				$category = Question::where(['qid' => $post['pid'], 'pid' => 0])->find();
				if(!$category) {
					$this->error('所选分类不存在！');
				}
			}

            $res = Question::where("qid", $post['id'])->field(true)->update($post);
            if ($res) $this->success('修改成功');
            $this->error('修改失败！');
        }
        $id = $this->request->get('id');
        $question = Question::get(['qid'=>$id]);

		// 获取所有分类
		$categories = Question::where(['pid' => 0])
			->order('sort', 'asc')
			->select();

		$this->assign([
			'question' => $question,
			'categories' => $categories
		]);

        $this->assign('question', $question);
        return $this->fetch();
    }

    public function add()
    {
        if ($this->request->isAjax()) {
            $post=$this->request->post();
            $post['business_id']=$_SESSION['Msg']['business_id'];

			// 获取经过XSS清理的answer内容
			$answer = $this->request->post('answer', '', '\app\Common::clearXSS');

			// 如果内容包含<a>标签，则使用DOMDocument进行处理
			if (strpos($answer, '<a') !== false) {
				// 创建新的DOM文档
				$dom = new \DOMDocument();

				// 保留UTF-8编码
				$answer = '<?xml encoding="UTF-8">' . $answer;

				// 加载HTML，抑制可能的无效HTML错误
				@$dom->loadHTML($answer, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);

				// 查找所有的锚点标签
				$links = $dom->getElementsByTagName('a');

				// 遍历每个锚点并添加我们的样式
				foreach ($links as $link) {
					$currentStyle = $link->getAttribute('style');
					if (!empty($currentStyle)) {
						// 添加到现有样式
						$link->setAttribute('style', $currentStyle . ';color:#13c9cb');
					} else {
						// 设置新样式
						$link->setAttribute('style', 'color:#13c9cb');
					}
				}

				// 获取处理后的HTML
				$answer = $dom->saveHTML();
			}

			$post['answer'] = $answer;

			// 验证pid是否存在且为分类
			$category = Question::where(['qid' => $post['pid'], 'pid' => 0])->find();
			if(!$category) {
				$this->error('所选分类不存在！');
			}

            // $post['answer']=$this->request->post('answer','','\app\Common::clearXSS');
            // if (mb_strlen($post['keyword'],'UTF8') > 8) $this->error('关键词不能大于8个字！');
            $sort = $this->request->post('sort/d',0);
            if (!is_int($sort)) $this->error('排序字段必须是整数！');
            $status = $this->request->post('status/d',0);
            if (!is_int($status)) $this->error('是否显示字段非法！');
            $res =Question::insert($post);
            if ($res) $this->success('添加成功');
            $this->error('添加失败！');
        }

		// 获取所有分类
		$categories = Question::where(['pid' => 0])->order('sort', 'asc')->select();
		$this->assign('categories', $categories);
        return $this->fetch();
    }

    public function remove()
    {
        $id = $this->request->get('id');
        if (Question::destroy(['qid' => $id])) $this->success('操作成功！');
        $this->error('操作失败！');
    }
}