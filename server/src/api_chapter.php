<?php
/**
 * 凡人修真2 · Year1 章节剧情链 P1（引擎＋主线 1~7 章）
 * 路由（见 public/index.php，由 coordinator 接入）：
 *   GET  /api/chapter/status   剧情面板视图模型（纯读：三线进度/落点/图鉴/旧闻/称号）
 *   POST /api/chapter/check    投递检查：追认扫描 → 按 cond 逐线逐章判定 → 日上限截取 → once 结算
 *   POST /api/chapter/open     打开已投递章节回看 {id}（返回全文＋断点续看位置）
 *   POST /api/chapter/advance  保存回看断点 {id, pos}（pos=段序号，客户端 2 行/段）
 *   POST /api/chapter/talk     寻 NPC 对话 {npc}：写当前落点标记（once）→ 顺带投递检查
 *   POST /api/chapter/event    系统动作事件上报 {type: craft|map}：写 first 标记/打造计数 → 投递检查
 * P2 追加（B3+P2 批）：
 *   POST /api/chapter/pay      pay_stone 落点动作：扣当前待付 hook 的灵石并写其标记 → 投递检查
 *   章节表补齐主线 8~14、市井 1~4、秘境 1~4（§三/§四逐章表，exp 按复算阶梯）；
 *   NPC 补齐老周/孟楼/聚宝伙计与后段节点；§2.3 D 类（灵根）cond 求值整理为
 *   注册表（ch_lg_cond_registry，B3 §2.7 形式化，键名与求值口径与 P1 直读版
 *   逐项一致，回归对照在 test_b3p2）；hook 类型注册表 CH_HOOK_REGISTRY。
 * 规矩（与 api_linggen.php / api_seclusion.php 同范式）：
 * - 设计依据：《章节剧情链设计.md》§二（字段/cond/hook/bonus 三字典）、§三（主线逐章表）、
 *   §六/§七（奖励清单/NPC 名册）；修为额度以《fanren2-year1-复算报告.md》阶梯为准
 *   （主2~3 各 5、主4~6 各 10、主7 为 25，覆盖设计稿 §6.2 原额度）。
 * - bonus 类型 `exp:<n>` 按设计 §2.5「一次性修为，直接加当前修为累计值」落到存档
 *   `cult` 字段（本游戏修为累计值字段即 cult，境界需求曲线 80×1.35^r 亦为 cult 口径，
 *   与复算报告分母一致）；不走等级经验 `exp` 字段。
 * - title/codex/lore 三类非数值奖励以 `title:<id>`/`codex:<name>`/`lore:<id>` 标记
 *   记入 quest_marks（chapterd 独占写、once 不覆盖），面板计数与清单由标记派生。
 * - 存档仅追加三个顶层对象：quest_status / quest_marks（设计 §2.6）＋ quest_meta
 *   （引擎账本：日投递计数、累计已得修为、打造事件计数、回看断点；设计未给落点，
 *   独立成键以免污染 marks 语义，见 BUILD-NOTES 存疑 1）。
 * - 投递检查是纯读判定＋once 结算：结算前查 quest_status[line] ≥ stage 直接跳过，
 *   重复触发/重复对话不重复发奖（设计 §2.8、C1）。
 * - 全部时间用服务端 time()；日界一律 Asia/Shanghai（与灵根 cui_week 同口径）。
 * - 灵根 cond（§2.3 D 类＋ part1 §2.7 冻结键名）只读 blob.linggen：对象缺失一律
 *   「不满足」不报错（C7 兜底）；`ce_done` 键名取自 part2 §3.1/§2.10 口径。
 * - 总开关：环境变量 GAME_CHAPTER_OFF 非空即关停（status 回 enabled=false、
 *   check 直接返回，字段保留不删，设计 R5/C6）。
 * - $now 参数仅供 CLI 自测注入（模拟日滚动），路由层不传，恒为 time()。
 */
declare(strict_types=1);

/* ---------- 常量（数字与键名唯一出处） ---------- */

const CH_TZ = 'Asia/Shanghai';
const CH_DAILY_CAP = 3;                       // §2.8 日投递上限（跨线合计）
/** realm 下标 → 大境界起始阶（与灵根 LG_MAJOR_START 同表：炼气9/筑基4/金丹4/元婴4/化神4/炼虚4/合体4/大乘1） */
const CH_MAJOR_START = [0, 9, 13, 17, 21, 25, 29, 33];
const CH_MAJOR_NAMES = ['炼气', '筑基', '金丹', '元婴', '化神', '炼虚', '合体', '大乘'];
/** 品阶序（part1 §2.7 root_tier_ge 用中文档名；B1 存档 tier 为英文 id，两边都认） */
const CH_TIER_RANK = ['zhuo' => 0, 'fan' => 1, 'liang' => 2, 'shang' => 3, 'tian' => 4,
                      '浊' => 0, '凡' => 1, '良' => 2, '上' => 3, '天' => 4];
const CH_LINES = [
    'main'   => ['name' => '主线·青岚遗册', 'total' => 14],
    'bazaar' => ['name' => '市井·三十年账', 'total' => 4],
    'ruins'  => ['name' => '秘境·渡口遗府', 'total' => 4],
];
const CH_CODEX_TOTAL = 12;                    // §6.1 A2
const CH_LORE_TOTAL = 10;                     // §6.1 A3

/** §6.1 称号名册（P1 涉及 2 个，其余 P2 章节发放时同表查名） */
const CH_TITLES = [
    'xinren' => '青岚新人', 'shangpeng' => '上鹏客', 'jubaozhu' => '聚宝少东',
    'shengren' => '传声人', 'qinglan_keqing' => '青岚刻名', 'liangqing' => '账清', 'dukouke' => '渡口客',
];
/** §6.1 图鉴名册：id => [名, 类, 一句话] */
const CH_CODEX = [
    'rumor'          => ['残页浮名', '传闻', '遇风洇名的旧册残页'],
    'cesuan'         => ['测灵老者', '传闻', '坊市口测灵摊主，阅人无数'],
    'chenyao'        => ['沉窑旧事', '传闻', '百年前一夜熄火的窑群'],
    'oldcellar'      => ['埋窖旧影', '传闻', '旧渠石门后的封存埋窖'],
    'yaobianqi'      => ['窑变素器', '器物', '沉窑复燃第一炉所出素器'],
    'yinyu'          => ['引玉', '器物', '凭之可入渡口遗府外阁'],
    'chenjiang'      => ['陈酱陶瓮', '器物', '卤摊老周守了三十年的陈酱'],
    'liangshou'      => ['百工梁手', '人物', '百工坊老师傅，话少手稳'],
    'ahuo'           => ['西市阿禾', '人物', '替人寄养灵宠蛋的兽匣摊主'],
    'menglu'         => ['摆渡人孟楼', '人物', '断桥摆渡人，祖上撑过遗府的船'],
    'laozhou'        => ['卤摊老周', '人物', '守一本三十年账册的凡人摊主'],
    'qingwuzhenren'  => ['青芜真人', '特殊', '把传承拆进坊市的炼虚散修'],
];
/** §6.1 旧闻名册：id => [标题, 正文]（P1 三条成稿；正文为表数据，后补不动引擎） */
const CH_LORE = [
    'qinglan' => ['青岚坊市志·残卷', '青岚坊市起于一条驼道，盛于沉窑窑火。百年前市声鼎沸，四方散修在此交易、寄养、托付身后事。窑熄之后人渐散，只剩旧册还记得。'],
    'kiln'    => ['沉窑旧闻·窑变纹', '沉窑器物成器时，天火在釉里走出纹路，识者称「窑变纹」。青芜当年那一窑，纹路皆与残页夹层所见相同，又称青纹。'],
    'buyefu'  => ['低价扫窑变器的神秘买主', '沉窑熄火次年，有散买主以低价扫走整批窑变器，成交名册独缺一页。那人不留名，只留一句话：器沉，则市散。'],
    'yinlufu' => ['引路符考', '引路符半截藏于兽匣寄存的蛋壳，半截随买主远行。两符合拢，方指旧渠石门。'],
    'qingwu'  => ['青芜真人·上', '青芜真人，百年前炼虚散修，不立门户，只看顾青岚坊市一镇烟火。'],
    'qingwu2' => ['青芜真人·下', '青芜算到大限，把毕生所藏拆进坊市各处，留给肯替坊市做事的人——册上浮现的名字，是他记下的做事者。'],
    'zhangbu' => ['三十年账', '老周的账册年年晒、从不擦。账在，人就还在市面上。'],
    'qingwu3' => ['青芜记·三文酱钱', '账册末页：「青芜记：欠老周酱钱三文，代偿者免。」原来真人也在人间账上。'],
    'dukou'   => ['渡口遗府·上', '遗府主人散尽家财，买「沉不下去的石头」修桥渡人，人笑他痴。'],
    'yifu'    => ['渡口遗府·下', '桥成之夜主人失踪，只留一句话：桥是渡人的，不是渡财的。'],
];

/**
 * 章节表（§2.2 字段；P1 落主线 1~7，P2 追加主线 8~14 与市井/秘境各 4 章，全表 22 章）。
 * cond 以 §2.3 字典的完整键串落表（键内含参，与设计 {"k","v"} 语义等价，见 BUILD-NOTES）；
 * bonus 为 {"t","v"} 对象数组（§2.2 原式）。exp 额度按复算阶梯：主2~3=5、主4~6/市1~2/秘2=10、
 * 主7~9/市3~4/秘3=25、主10~13/秘4=50、主14=100；主1 与秘1 无 exp（设计 §6.2 口径）。
 */
const CH_CHAPTERS = [
    [
        'id' => 'chapter_main_01', 'line' => 'main', 'stage' => 1, 'title' => '落魄坊市',
        'cond' => [], 'minrealm' => 0, 'npc' => 'cesuan',
        'bonus' => [['t' => 'lore', 'v' => 'qinglan'], ['t' => 'codex', 'v' => 'rumor']],
        'text' => "你随商队入青岚坊市。\n市声零落，摊主多在打盹。\n忽有一册自货担顶滑落，\n你伸手接住——册页残半，\n墨迹却自己洇出一个名字，\n又缓缓淡去，如水中沙。\n抬头再看，货担已空，人无踪。",
        'hook' => 'ritual_ce', 'hooktxt' => '去寻测灵老者，问册中来历', 'once' => 1, 'setstage' => 1,
    ],
    [
        'id' => 'chapter_main_02', 'line' => 'main', 'stage' => 2, 'title' => '册上有名',
        'cond' => ['stage_ge:main:1', 'ce_done'], 'minrealm' => 0, 'npc' => 'cesuan',
        'bonus' => [['t' => 'exp', 'v' => 5], ['t' => 'codex', 'v' => 'cesuan']],
        'text' => "测灵老者眯眼端详残册，\n指腹抚过洇开的墨迹：\n「这是青芜旧册，百年了。\n册页散了，因果还系着。」\n他劝你先测灵安身——\n「根定了，册才认人。」",
        'hook' => 'npc:wangpopo:rumor', 'hooktxt' => '去南街寻王婆婆打听旧事', 'once' => 1, 'setstage' => 2,
    ],
    [
        'id' => 'chapter_main_03', 'line' => 'main', 'stage' => 3, 'title' => '人间烟火',
        'cond' => ['stage_ge:main:2', 'mark:wangpopo_rumor', 'gong_ge:1'], 'minrealm' => 0, 'npc' => 'wangpopo',
        'bonus' => [['t' => 'exp', 'v' => 5], ['t' => 'title', 'v' => 'xinren']],
        'text' => "王婆婆的茶摊支在老槐下，\n她讲当年市声鼎沸：\n窑火彻夜，驼铃不歇。\n「做实事的人，得青眼。」\n如今坊市凋敝，她叹气：\n「百工坊缺人，先学手艺。」",
        'hook' => 'npc:liangshou:apprentice', 'hooktxt' => '去百工坊寻梁手当学徒', 'once' => 1, 'setstage' => 3,
    ],
    [
        'id' => 'chapter_main_04', 'line' => 'main', 'stage' => 4, 'title' => '百工一课',
        'cond' => ['stage_ge:main:3', 'mark:liangshou_apprentice'], 'minrealm' => 0, 'npc' => 'liangshou',
        'bonus' => [['t' => 'exp', 'v' => 10], ['t' => 'codex', 'v' => 'liangshou'], ['t' => 'lore', 'v' => 'kiln']],
        'text' => "梁手收你作学徒，递来锤。\n「器有价，手艺无价。」\n首件成品出炉，他忽道：\n你工具包里的残页夹层，\n「这纹，是窑变纹。」\n「再见同类器物，收好。」",
        'hook' => 'npc:baobao:appraise', 'hooktxt' => '拿残页去请宝掌柜掌眼', 'once' => 1, 'setstage' => 4,
    ],
    [
        'id' => 'chapter_main_05', 'line' => 'main', 'stage' => 5, 'title' => '宝楼掌眼',
        'cond' => ['stage_ge:main:4', 'mark:baobao_appraise', 'mark:first_trade'], 'minrealm' => 0, 'npc' => 'baobao',
        'bonus' => [['t' => 'exp', 'v' => 10], ['t' => 'title', 'v' => 'shangpeng']],
        'text' => "宝掌柜取旧成交底册比对，\n指尖停在一页：「沉窑。」\n「百年前一夜熄火的窑群，\n残页这纸，出自那里。」\n他合上册子，笑指柜台：\n「先开张做头单，再说话。」",
        'hook' => 'npc:baobao:ledger', 'hooktxt' => '回万宝楼向宝掌柜报成交', 'once' => 1, 'setstage' => 5,
    ],
    [
        'id' => 'chapter_main_06', 'line' => 'main', 'stage' => 6, 'title' => '沉窑旧事',
        'cond' => ['stage_ge:main:5', 'mark:baobao_ledger'], 'minrealm' => 0, 'npc' => 'baobao',
        'bonus' => [['t' => 'exp', 'v' => 10], ['t' => 'codex', 'v' => 'chenyao'], ['t' => 'lore', 'v' => 'buyefu']],
        'text' => "宝掌柜又翻开底册细说：\n沉窑熄火那年，一批\n窑变器被散买主扫走，\n名册独独缺了一页——\n那页纸质，与你残页\n分毫不差。线索断在此。",
        'hook' => 'npc:ahuo:adopt', 'hooktxt' => '去西市寻阿禾与她的兽匣', 'once' => 1, 'setstage' => 6,
    ],
    [
        'id' => 'chapter_main_07', 'line' => 'main', 'stage' => 7, 'title' => '兽匣藏灵',
        'cond' => ['stage_ge:main:6', 'mark:ahuo_adopt', 'mark:first_egg'], 'minrealm' => 0, 'npc' => 'ahuo',
        'bonus' => [['t' => 'exp', 'v' => 25], ['t' => 'codex', 'v' => 'ahuo']],
        'text' => "西市阿禾守着一匣灵宠蛋，\n「老主顾百年寄存的，\n说，等一个有缘人。」\n你助她安顿，结下首宠；\n蛋壳内侧，一道符纹\n与残页上的，如出一辙。",
        'hook' => 'npc:ahuo:fudges', 'hooktxt' => '请阿禾辨蛋壳符纹', 'once' => 1, 'setstage' => 7,
    ],
    /* ---- P2 主线后段（§三逐章表；exp 按复算阶梯） ---- */
    [
        'id' => 'chapter_main_08', 'line' => 'main', 'stage' => 8, 'title' => '符纹同源',
        'cond' => ['stage_ge:main:7', 'mark:ahuo_fudges', 'mark:first_map'], 'minrealm' => 0, 'npc' => 'ahuo',
        'bonus' => [['t' => 'exp', 'v' => 25], ['t' => 'lore', 'v' => 'yinlufu']],
        'text' => "阿禾翻出百年前的寄存契，\n指尖停在蛋壳符纹上：\n「这是引路符，半截。」\n「另一半，在走得最远的\n买主手里——他常年探宝。」\n「你也去碰碰运气吧。」",
        'hook' => 'npc:ahuo:banfu', 'hooktxt' => '带探宝所得回示阿禾', 'once' => 1, 'setstage' => 8,
    ],
    [
        'id' => 'chapter_main_09', 'line' => 'main', 'stage' => 9, 'title' => '聚宝入伙',
        'cond' => ['stage_ge:main:8', 'mark:ahuo_banfu', 'stone_ge:2000'], 'minrealm' => 0, 'npc' => 'jubao',
        'bonus' => [['t' => 'exp', 'v' => 25], ['t' => 'title', 'v' => 'jubaozhu']],
        'text' => "两半符纹合拢，指向坊市\n地下的旧渠。渠口石门\n认信物不认人——需一枚\n聚宝斋的掌眼印。柜上\n伙计拨着算盘：「入伙\n两千灵石，印管一辈子。」",
        'hook' => 'pay_stone:2000:jubao_huoji', 'hooktxt' => '凑两千灵石入伙聚宝斋', 'once' => 1, 'setstage' => 9,
    ],
    [
        'id' => 'chapter_main_10', 'line' => 'main', 'stage' => 10, 'title' => '石门渠影',
        'cond' => ['stage_ge:main:9', 'mark:jubao_huoji', 'realm_ge:1'], 'minrealm' => 1, 'npc' => 'cesuan',
        'bonus' => [['t' => 'exp', 'v' => 50], ['t' => 'codex', 'v' => 'oldcellar'], ['t' => 'lore', 'v' => 'qingwu']],
        'text' => "掌眼印按上石门，低鸣\n声里，石门认印而开。\n旧渠尽头，埋窖一孔：\n窑变器一窑，兽卵一匣，\n名册半页——末页空着，\n小字候人以心术补册。",
        'hook' => 'npc:cesuan:duice', 'hooktxt' => '携窖中所见回问测灵老者', 'once' => 1, 'setstage' => 10,
    ],
    [
        'id' => 'chapter_main_11', 'line' => 'main', 'stage' => 11, 'title' => '青芜其人',
        'cond' => ['stage_ge:main:10', 'mark:cesuan_duice'], 'minrealm' => 0, 'npc' => 'cesuan',
        'bonus' => [['t' => 'exp', 'v' => 50], ['t' => 'lore', 'v' => 'qingwu2']],
        'text' => "测灵老者终于道尽原委：\n青芜真人，百年前炼虚\n散修，不立门户，只身\n看顾坊市一镇烟火。\n窑、铺、兽、图皆他手笔，\n大限前拆进坊市各处——\n「等肯做事的人走完。」",
        'hook' => 'npc:liangshou:tuopu', 'hooktxt' => '回百工坊助梁手开窑', 'once' => 1, 'setstage' => 11,
    ],
    [
        'id' => 'chapter_main_12', 'line' => 'main', 'stage' => 12, 'title' => '开窑见器',
        'cond' => ['stage_ge:main:11', 'mark:liangshou_tuopu', 'gong_ge:10'], 'minrealm' => 0, 'npc' => 'liangshou',
        'bonus' => [['t' => 'exp', 'v' => 50], ['t' => 'codex', 'v' => 'yaobianqi']],
        'text' => "梁手按窖中封窑的火路，\n重启沉窑第一炉。\n你助阵添柴看火，窑口\n青烟起时，满坊侧目——\n熄了百年的窑，复燃了。\n开窑得窑变素器一件，\n釉里青纹，如残页夹层。",
        'hook' => 'npc:wangpopo:gaosu', 'hooktxt' => '把开窑的消息说与王婆婆', 'once' => 1, 'setstage' => 12,
    ],
    [
        'id' => 'chapter_main_13', 'line' => 'main', 'stage' => 13, 'title' => '市声鼎沸',
        'cond' => ['stage_ge:main:12', 'mark:wangpopo_gaosu'], 'minrealm' => 0, 'npc' => 'wangpopo',
        'bonus' => [['t' => 'exp', 'v' => 50], ['t' => 'title', 'v' => 'shengren']],
        'text' => "王婆婆把开窑旧事编成\n新曲，教孩童传唱。\n坊市人流渐回，市声\n一日热过一日。她笑说：\n「册上最后一笔因果，\n在等你去石门前结清。」",
        'hook' => 'npc:cesuan:fenye', 'hooktxt' => '集齐残页，赴旧渠石门焚页', 'once' => 1, 'setstage' => 13,
    ],
    [
        'id' => 'chapter_main_14', 'line' => 'main', 'stage' => 14, 'title' => '焚页刻名',
        'cond' => ['stage_ge:main:13', 'realm_ge:1'], 'minrealm' => 1, 'npc' => 'cesuan',
        'bonus' => [['t' => 'exp', 'v' => 100], ['t' => 'title', 'v' => 'qinglan_keqing'], ['t' => 'codex', 'v' => 'qingwuzhenren']],
        'text' => "筑基雷音里，你在石门\n前焚尽残页，祭青芜。\n灰烬落处，石面缓缓\n浮出新刻的名字——\n正是你自己。册完了，\n传承在你，不在册。\n路，才刚刚起头。",
        'hook' => '', 'hooktxt' => '主线完·Year2 再会', 'once' => 1, 'setstage' => 14,
    ],
    /* ---- P2 市井线《三十年账》（§四 4.1；cond 零主线引用） ---- */
    [
        'id' => 'chapter_bazaar_01', 'line' => 'bazaar', 'stage' => 1, 'title' => '半碟卤味',
        'cond' => ['mark:wangpopo_rumor'], 'minrealm' => 0, 'npc' => 'zhoulu',
        'bonus' => [['t' => 'codex', 'v' => 'laozhou'], ['t' => 'exp', 'v' => 10]],
        'text' => "老周的卤味摊支在南街\n口，你要了半碟卤味。\n摊角压着一本油浸账册，\n写满修士名号，全是\n赊账——最老一笔，\n是三十年前的陈酱钱。",
        'hook' => 'npc:zhoulu:zhang', 'hooktxt' => '听老周讲讲这本账', 'once' => 1, 'setstage' => 1,
    ],
    [
        'id' => 'chapter_bazaar_02', 'line' => 'bazaar', 'stage' => 2, 'title' => '三十年账',
        'cond' => ['stage_ge:bazaar:1', 'mark:zhoulu_zhang'], 'minrealm' => 0, 'npc' => 'zhoulu',
        'bonus' => [['t' => 'exp', 'v' => 10], ['t' => 'lore', 'v' => 'zhangbu']],
        'text' => "老周讲赊账的诸人：\n有飞升的，有坐化的，\n有再没回来的。账他\n年年晒、从不擦——\n「账在，人就还在\n市面上，没走远。」",
        'hook' => 'npc:baobao:guadan', 'hooktxt' => '陪老周去万宝楼挂单陈酱', 'once' => 1, 'setstage' => 2,
    ],
    [
        'id' => 'chapter_bazaar_03', 'line' => 'bazaar', 'stage' => 3, 'title' => '陈酱出楼',
        'cond' => ['stage_ge:bazaar:2', 'mark:baobao_guadan', 'mark:first_trade'], 'minrealm' => 0, 'npc' => 'baobao',
        'bonus' => [['t' => 'exp', 'v' => 25], ['t' => 'codex', 'v' => 'chenjiang']],
        'text' => "陈酱方在万宝楼成交，\n买家竟是当年赊账\n修士的弟子，还附一坛\n灵蜜作谢：「师父说，\n欠摊上的账，不能\n带进洞府里去。」",
        'hook' => 'npc:zhoulu:qingzhang', 'hooktxt' => '把成交的消息说与老周', 'once' => 1, 'setstage' => 3,
    ],
    [
        'id' => 'chapter_bazaar_04', 'line' => 'bazaar', 'stage' => 4, 'title' => '账清人散',
        'cond' => ['stage_ge:bazaar:3', 'mark:zhoulu_qingzhang'], 'minrealm' => 0, 'npc' => 'zhoulu',
        'bonus' => [['t' => 'exp', 'v' => 25], ['t' => 'title', 'v' => 'liangqing'], ['t' => 'lore', 'v' => 'qingwu3']],
        'text' => "老周把账册烧了，请\n全街吃卤味。火光里\n账册末页一行小字：\n「青芜记：欠老周酱钱\n三文，代偿者免。」\n原来真人也欠着账。",
        'hook' => '', 'hooktxt' => '市井线完·账清人不散', 'once' => 1, 'setstage' => 4,
    ],
    /* ---- P2 秘境线《渡口遗府》（§四 4.2；cond 零主线引用） ---- */
    [
        'id' => 'chapter_ruins_01', 'line' => 'ruins', 'stage' => 1, 'title' => '同图断桥',
        'cond' => ['mark:first_map'], 'minrealm' => 0, 'npc' => 'menglu',
        'bonus' => [['t' => 'codex', 'v' => 'menglu']],
        'text' => "你翻检用过的藏宝图，\n残边竟都绘着断桥。\n摆渡人孟楼一篙点住\n图角：「图是人画的，\n画图的那一家，\n你还没见过。」",
        'hook' => 'npc:menglu:qiao', 'hooktxt' => '向孟楼打听断桥来历', 'once' => 1, 'setstage' => 1,
    ],
    [
        'id' => 'chapter_ruins_02', 'line' => 'ruins', 'stage' => 2, 'title' => '摆渡人说',
        'cond' => ['stage_ge:ruins:1', 'mark:menglu_qiao'], 'minrealm' => 0, 'npc' => 'menglu',
        'bonus' => [['t' => 'exp', 'v' => 10], ['t' => 'lore', 'v' => 'dukou']],
        'text' => "孟楼说，祖上给遗府\n主人撑过船。那人散尽\n家财，买「沉不下去的\n石头」修桥，人笑他痴。\n桥成之夜，人没了，\n只留话：凭引玉进外阁。",
        'hook' => 'npc:menglu:yupei', 'hooktxt' => '接下孟楼的半枚引玉', 'once' => 1, 'setstage' => 2,
    ],
    [
        'id' => 'chapter_ruins_03', 'line' => 'ruins', 'stage' => 3, 'title' => '半枚引玉',
        'cond' => ['stage_ge:ruins:2', 'mark:menglu_yupei', 'gong_ge:3'], 'minrealm' => 0, 'npc' => 'liangshou',
        'bonus' => [['t' => 'exp', 'v' => 25], ['t' => 'codex', 'v' => 'yinyu']],
        'text' => "半枚引玉缺口古怪，\n孟楼说，得找手艺好的\n用窑火补。梁手以窑火\n复合了引玉，不收钱：\n「替我看一眼外阁，\n回来讲给我听。」",
        'hook' => 'npc:liangshou:jiaoyu', 'hooktxt' => '携复合引玉赴断桥', 'once' => 1, 'setstage' => 3,
    ],
    [
        'id' => 'chapter_ruins_04', 'line' => 'ruins', 'stage' => 4, 'title' => '外阁一夜',
        'cond' => ['stage_ge:ruins:3', 'mark:liangshou_jiaoyu'], 'minrealm' => 0, 'npc' => 'liangshou',
        'bonus' => [['t' => 'exp', 'v' => 50], ['t' => 'title', 'v' => 'dukouke'], ['t' => 'lore', 'v' => 'yifu']],
        'text' => "月夜，桥心石阶浮出。\n外阁只一灯一册，遗府\n主人留书在册上：\n「桥是渡人的，\n不是渡财的。」册尾，\n盖着青芜真人的印。",
        'hook' => '', 'hooktxt' => '秘境线完·桥自渡人', 'once' => 1, 'setstage' => 4,
    ],
];

/**
 * NPC 名册（§七；P1 五人）。nodes 为对话标记写入点：key=落点节点名（与章节 hook
 * `npc:<id>:<node>` 对应），mark=写入的 quest_marks 键，lines=该节点对话（≤2 行）。
 * root=无待办节点时的默认白话。寻到 NPC 写哪个标记由「已投递章的 hook」决定，
 * 不由客户端指定（防伪造标记）。
 */
const CH_NPCS = [
    'cesuan' => [
        'name' => '测灵老者', 'place' => '坊市口·测灵摊',
        'root' => ['测灵老者摇着蒲扇，眯眼看你：', '「根骨之事，急不得。」'],
        'nodes' => [
            'duice' => ['mark' => 'cesuan_duice', 'lines' => ['测灵老者抚着窖中名册拓影：', '「有些话，是时候说了。」']],
            'fenye' => ['mark' => 'cesuan_fenye', 'lines' => ['测灵老者望向旧渠方向：', '「去吧，石门前见分晓。」']],
        ],
    ],
    'wangpopo' => [
        'name' => '王婆婆', 'place' => '南街·老槐茶摊',
        'root' => ['王婆婆给你斟了碗粗茶：', '「坊市旧事，老婆子都记着。」'],
        'nodes' => [
            'rumor' => ['mark' => 'wangpopo_rumor', 'lines' => ['王婆婆压低声音：「打听旧事？」', '「青芜那册子，我年轻时见过。」']],
            'gaosu' => ['mark' => 'wangpopo_gaosu', 'lines' => ['王婆婆听完开窑的事，拍腿笑：', '「好！这曲子我来编。」']],
        ],
    ],
    'liangshou' => [
        'name' => '梁手', 'place' => '百工坊',
        'root' => ['梁手头也不抬，锤声不停：', '「看货去柜上，学艺先站稳。」'],
        'nodes' => [
            'apprentice' => ['mark' => 'liangshou_apprentice', 'lines' => ['梁手掂了掂你打的成品：', '「手稳。留下吧，学徒。」']],
            'tuopu' => ['mark' => 'liangshou_tuopu', 'lines' => ['梁手卷起袖子，难得话多：', '「开窑的火路，我还记得。」']],
            'jiaoyu' => ['mark' => 'liangshou_jiaoyu', 'lines' => ['梁手以窑火细细复合引玉：', '「拿好。替我看一眼外阁。」']],
        ],
    ],
    'baobao' => [
        'name' => '宝掌柜', 'place' => '万宝楼',
        'root' => ['宝掌柜拨着算盘，笑眯眯：', '「客官，看看货？」'],
        'nodes' => [
            'appraise' => ['mark' => 'baobao_appraise', 'lines' => ['宝掌柜掌灯细看残页：', '「这纸……是沉窑的纸。」']],
            'ledger'   => ['mark' => 'baobao_ledger', 'lines' => ['宝掌柜翻开旧成交底册，', '「缺的那页，有说法了。」']],
            'guadan'   => ['mark' => 'baobao_guadan', 'lines' => ['宝掌柜替老周把陈酱挂上单：', '「这坛酱，比灵石还沉。」']],
        ],
    ],
    'ahuo' => [
        'name' => '阿禾', 'place' => '西市·兽匣摊',
        'root' => ['阿禾正给蛋匣换软草：', '「轻些声，蛋在睡呢。」'],
        'nodes' => [
            'adopt'  => ['mark' => 'ahuo_adopt', 'lines' => ['阿禾抱起兽匣：「寄存百年，」', '「就等个肯照看的人。」']],
            'fudges' => ['mark' => 'ahuo_fudges', 'lines' => ['阿禾指尖描过蛋壳符纹：', '「引路符的半截，在这儿。」']],
            'banfu'  => ['mark' => 'ahuo_banfu', 'lines' => ['阿禾把探宝所得对着半符细看：', '「纹路对上了，是它。」']],
        ],
    ],
    /* ---- P2 追加 NPC（§5 名册：老周/孟楼/聚宝伙计） ---- */
    'zhoulu' => [
        'name' => '老周', 'place' => '南街口·卤味摊',
        'root' => ['老周掀开卤锅，香气扑面：', '「先吃，账的事不急。」'],
        'nodes' => [
            'zhang'     => ['mark' => 'zhoulu_zhang', 'lines' => ['老周把油浸账册推给你看：', '「喏，三十年的账都在这。」']],
            'qingzhang' => ['mark' => 'zhoulu_qingzhang', 'lines' => ['老周接过成交的信，怔了半晌：', '「……账清了，人也散了。」']],
        ],
    ],
    'menglu' => [
        'name' => '孟楼', 'place' => '渡口·断桥',
        'root' => ['孟楼撑篙立在渡口，', '「过河，还是问桥？」'],
        'nodes' => [
            'qiao'  => ['mark' => 'menglu_qiao', 'lines' => ['孟楼指着上游的断桥：', '「那桥的故事，长着呢。」']],
            'yupei' => ['mark' => 'menglu_yupei', 'lines' => ['孟楼从怀里摸出半枚玉，', '「接好，这是引玉。」']],
        ],
    ],
    'jubao' => [
        'name' => '聚宝伙计', 'place' => '聚宝斋',
        'root' => ['聚宝伙计拨着金算盘，头也不抬：', '「入伙两千，掌眼印管用。」'],
        'nodes' => [], // 标记由 pay_stone 钩子（chapter/pay）写，不经交谈节点
    ],
];

class ChapterFlowEx extends Exception
{
    public string $cErr;
    public function __construct(string $err, string $msg)
    {
        $this->cErr = $err;
        parent::__construct($msg);
    }
}
function ch_fail(string $err, string $msg): void
{
    throw new ChapterFlowEx($err, $msg);
}

function ch_enabled(): bool
{
    $v = getenv('GAME_CHAPTER_OFF');
    return $v === false || $v === '' || $v === '0';
}

/* ---------- 纯函数 ---------- */

/** realm 下标（0~33）→ 大境界下标（0~7），与 lg_major_of 同表 */
function ch_major_of(int $realm): int
{
    $major = 0;
    foreach (CH_MAJOR_START as $i => $start) {
        if ($realm >= $start) {
            $major = $i;
        }
    }
    return $major;
}

/** 日界 "Y-m-d"（Asia/Shanghai，与灵根同口径） */
function ch_day_key(int $now): string
{
    $dt = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone(CH_TZ));
    return $dt->format('Y-m-d');
}

/** 按 id 查章节（表内线性扫，章数小） */
function ch_chapter_by_id(string $id): ?array
{
    foreach (CH_CHAPTERS as $c) {
        if ($c['id'] === $id) {
            return $c;
        }
    }
    return null;
}

/** 某线 stage=n 的章节 */
function ch_chapter_at(string $line, int $stage): ?array
{
    foreach (CH_CHAPTERS as $c) {
        if ($c['line'] === $line && (int)$c['stage'] === $stage) {
            return $c;
        }
    }
    return null;
}

/* ---------- 存档 quest 三件套（读取兜底，§2.6/§3.3 口径） ---------- */

function ch_meta_default(): array
{
    return ['day' => '', 'delivered' => 0, 'exp_total' => 0, 'craft' => 0, 'reading' => []];
}

/** 从 blob 取 quest_status/quest_marks/quest_meta（缺失按 0/{}/默认兜底，不生成空对象语义由写端控制） */
function ch_quest_of(array $blob): array
{
    $status = isset($blob['quest_status']) && is_array($blob['quest_status']) ? $blob['quest_status'] : [];
    $marks = isset($blob['quest_marks']) && is_array($blob['quest_marks']) ? $blob['quest_marks'] : [];
    $meta = ch_meta_default();
    if (isset($blob['quest_meta']) && is_array($blob['quest_meta'])) {
        foreach ($meta as $k => $v) {
            if (array_key_exists($k, $blob['quest_meta'])) {
                $meta[$k] = $blob['quest_meta'][$k];
            }
        }
    }
    $meta['delivered'] = (int)$meta['delivered'];
    $meta['exp_total'] = (int)$meta['exp_total'];
    $meta['craft'] = (int)$meta['craft'];
    if (!is_array($meta['reading'])) {
        $meta['reading'] = [];
    }
    return ['status' => $status, 'marks' => $marks, 'meta' => $meta];
}

function ch_quest_put(array $blob, array $q): array
{
    $blob['quest_status'] = $q['status'];
    $blob['quest_marks'] = $q['marks'];
    $blob['quest_meta'] = $q['meta'];
    return $blob;
}

/** 百工坊累计打造计数：服务端事件计数与档内 crafted 成品数取大（追认下限，§2.10） */
function ch_gong_count(array $blob, array $meta): int
{
    $crafted = 0;
    foreach (['gear', 'warehouse'] as $bag) {
        if (isset($blob[$bag]) && is_array($blob[$bag])) {
            foreach ($blob[$bag] as $it) {
                if (is_array($it) && !empty($it['crafted'])) {
                    $crafted++;
                }
            }
        }
    }
    return max((int)($meta['craft'] ?? 0), $crafted);
}

/** 追认扫描（§2.10）：生涯数据已满足的 first 类标记在检查时置位（once、不覆盖） */
function ch_recognize(array $blob, array $q): array
{
    if ((int)($blob['trade']['count'] ?? 0) >= 1 && empty($q['marks']['first_trade'])) {
        $q['marks']['first_trade'] = 1;
    }
    $eggs = (int)($blob['beast']['eggs'] ?? 0) + (int)($blob['p12']['eggs'] ?? 0);
    $pets = isset($blob['beast']['list']) && is_array($blob['beast']['list']) ? count($blob['beast']['list']) : 0;
    if (($eggs >= 1 || $pets >= 1) && empty($q['marks']['first_egg'])) {
        $q['marks']['first_egg'] = 1;
    }
    if (ch_gong_count($blob, $q['meta']) >= 1 && empty($q['marks']['first_craft'])) {
        $q['marks']['first_craft'] = 1;
    }
    return $q;
}

/* ---------- hook 类型注册表（设计 §2.4；B3 §2.7 形式化） ----------
 * hook 是正向条件机：chapter 字段 hook 给「下一步动作提示＋凝固后的结算锚点」。
 * carrier = 哪个动作面负责写其标记。章节表 hook 头必须在此注册（自测静态断言）。
 */
const CH_HOOK_REGISTRY = [
    'npc'          => ['form' => 'npc:<npc_id>:<node>', 'carrier' => 'talk', 'note' => '与 NPC 交谈至该节点'],
    'craft_first'  => ['form' => 'craft_first', 'carrier' => 'event:craft', 'note' => '首次打造成功（事件上报）'],
    'egg_first'    => ['form' => 'egg_first', 'carrier' => 'recognize', 'note' => '首次得蛋（追认扫描）'],
    'trade_first'  => ['form' => 'trade_first', 'carrier' => 'recognize', 'note' => '首次成交（追认扫描）'],
    'map_first'    => ['form' => 'map_first', 'carrier' => 'event:map', 'note' => '首次开图（事件上报）'],
    'pay_stone'    => ['form' => 'pay_stone:<n>:<mark>', 'carrier' => 'chapter_pay', 'note' => '在章节面板付灵石（P2 启用）'],
    'ritual_ce'    => ['form' => 'ritual_ce', 'carrier' => 'linggen_panel', 'note' => '测灵仪式（灵根面板）'],
    'realm_up'     => ['form' => 'realm_up', 'carrier' => 'check', 'note' => '突破后走投递检查求值'],
];

/* ---------- cond 求值（§2.3 字典；未知键一律不满足，保守口径） ----------
 * B3 §2.7 注册形式化：D 类（灵根直读）8 键抽出为注册表 ch_lg_cond_registry
 * （键名冻结、求值体与 P1 直读 switch 逐句一致；A/B/C 类键仍在主 switch 内）。
 * 回归对照：test_b3p2 以 P1 直读版副本逐项比对矩阵。
 */

/** §2.3 D 类 cond 注册表：键头 → 求值闭包（入参 blob/章节状态/键参数段） */
function ch_lg_cond_registry(): array
{
    return [
        // part2 §3.1/§2.10 口径：读 linggen.ce_done；无对象→不满足（C7）
        'ce_done' => function (array $blob, array $q, array $p): bool {
            $lg = isset($blob['linggen']) && is_array($blob['linggen']) ? $blob['linggen'] : null;
            return $lg !== null && !empty($lg['ce_done']);
        },
        'root' => function (array $blob, array $q, array $p): bool {
            $lg = isset($blob['linggen']) && is_array($blob['linggen']) ? $blob['linggen'] : null;
            return $lg !== null && (string)($lg['root'] ?? '') === (string)($p[1] ?? '');
        },
        'root_sub' => function (array $blob, array $q, array $p): bool {
            $lg = isset($blob['linggen']) && is_array($blob['linggen']) ? $blob['linggen'] : null;
            return $lg !== null && (string)($lg['sub'] ?? '') === (string)($p[1] ?? '');
        },
        'root_purity_ge' => function (array $blob, array $q, array $p): bool {
            $lg = isset($blob['linggen']) && is_array($blob['linggen']) ? $blob['linggen'] : null;
            return $lg !== null && (int)($lg['purity'] ?? 0) >= (int)($p[1] ?? 0);
        },
        'root_tier_ge' => function (array $blob, array $q, array $p): bool {
            $lg = isset($blob['linggen']) && is_array($blob['linggen']) ? $blob['linggen'] : null;
            if ($lg === null) {
                return false;
            }
            $cur = CH_TIER_RANK[(string)($lg['tier'] ?? '')] ?? null;
            $want = CH_TIER_RANK[(string)($p[1] ?? '')] ?? null;
            return $cur !== null && $want !== null && $cur >= $want;
        },
        'root_variant_done' => function (array $blob, array $q, array $p): bool {
            $lg = isset($blob['linggen']) && is_array($blob['linggen']) ? $blob['linggen'] : null;
            return $lg !== null && !empty($lg['variant']);
        },
        'root_dual' => function (array $blob, array $q, array $p): bool {
            $lg = isset($blob['linggen']) && is_array($blob['linggen']) ? $blob['linggen'] : null;
            return $lg !== null && !empty($lg['sub']);
        },
        'root_hunyuan' => function (array $blob, array $q, array $p): bool {
            $lg = isset($blob['linggen']) && is_array($blob['linggen']) ? $blob['linggen'] : null;
            return $lg !== null && (string)($lg['root'] ?? '') === 'hunyuan';
        },
    ];
}

function ch_cond_ok(array $blob, array $q, string $key): bool
{
    $p = explode(':', $key);
    $reg = ch_lg_cond_registry();
    if (isset($reg[$p[0]])) {
        return $reg[$p[0]]($blob, $q, $p);
    }
    switch ($p[0]) {
        case 'stage_ge':
            return (int)($q['status'][$p[1] ?? ''] ?? 0) >= (int)($p[2] ?? 0);
        case 'realm_ge':
            return ch_major_of((int)($blob['player']['realm'] ?? 0)) >= (int)($p[1] ?? 0);
        case 'stone_ge':
            return (int)($blob['stones'] ?? 0) >= (int)($p[1] ?? 0);
        case 'gong_ge':
            return ch_gong_count($blob, $q['meta']) >= (int)($p[1] ?? 0);
        case 'mark':
            return !empty($q['marks'][$p[1] ?? '']);
    }
    return false;
}

function ch_conds_ok(array $blob, array $q, array $conds): bool
{
    foreach ($conds as $key) {
        if (!ch_cond_ok($blob, $q, (string)$key)) {
            return false;
        }
    }
    return true;
}

/** 未满足 cond 的人话提示（面板「要求」展示用，§8.2） */
function ch_cond_hint(array $blob, array $q, string $key): ?string
{
    if (ch_cond_ok($blob, $q, $key)) {
        return null;
    }
    $p = explode(':', $key);
    switch ($p[0]) {
        case 'stage_ge':
            return '先完成上一章';
        case 'realm_ge':
            return '需达到' . (CH_MAJOR_NAMES[(int)($p[1] ?? 0)] ?? '') . '境界';
        case 'stone_ge':
            return '需持有灵石 ' . (int)($p[1] ?? 0) . '（现 ' . (int)($blob['stones'] ?? 0) . '）';
        case 'gong_ge':
            return '百工坊打造累计 ' . (int)($p[1] ?? 0) . ' 次（现 ' . ch_gong_count($blob, $q['meta']) . '）';
        case 'ce_done':
            return '先完成测灵（主城·灵根）';
        case 'root':
        case 'root_sub':
        case 'root_purity_ge':
        case 'root_tier_ge':
        case 'root_variant_done':
        case 'root_dual':
        case 'root_hunyuan':
            return '灵根条件未满足（主城·灵根）';
        case 'mark':
            $name = (string)($p[1] ?? '');
            $fixed = [
                'first_trade' => '先在万宝楼完成一单交易',
                'first_egg'   => '先结成第一只灵宠',
                'first_craft' => '先在百工坊打造一件器物',
                'first_map'   => '先用一张藏宝图探宝',
            ];
            if (isset($fixed[$name])) {
                return $fixed[$name];
            }
            // NPC 对话标记：反查写它的章节 hook，用其 hooktxt 作提示
            foreach (CH_CHAPTERS as $c) {
                $h = explode(':', (string)$c['hook']);
                if (($h[0] ?? '') === 'npc' && isset(CH_NPCS[$h[1] ?? '']['nodes'][$h[2] ?? ''])
                    && CH_NPCS[$h[1]]['nodes'][$h[2]]['mark'] === $name) {
                    return (string)$c['hooktxt'];
                }
            }
            return '完成前置事项：' . $name;
    }
    return '条件未满足';
}

/* ---------- bonus 发放（§2.5 字典；结算与 stage 推进同事务，once） ---------- */

function ch_bonus_txt(array $bonus): string
{
$parts = [];
foreach ($bonus as $b) {
$t = (string)($b['t']?? '');
$v = $b['v']?? null;
if ($t === 'exp') {
$parts[] = '修为+'. (int)$v;
} elseif ($t === 'title') {
$parts[] = '称号';
} elseif ($t === 'codex') {
$parts[] = '图鉴·'. (CH_CODEX[(string)$v][0]?? (string)$v);
} elseif ($t === 'lore') {
$parts[] = '旧闻·'. (CH_LORE[(string)$v][0]?? (string)$v);
}
}
return implode('，', $parts);
}

/** 在已规范化的 $q 与 $blob 上发放一章奖励（调用方负责落盘与 stage 推进） */
function ch_grant(array $blob, array $q, array $chapter): array
{
foreach ((array)$chapter['bonus'] as $b) {
$t = (string)($b['t']?? '');
$v = $b['v']?? null;
if ($t === 'exp') {
$n = (int)$v;
if ($n > 0) {
$blob['cult'] = (int)($blob['cult']?? 0) + $n; // 修为累计值字段（§2.5 注，见文件头）
$q['meta']['exp_total'] = (int)$q['meta']['exp_total'] + $n;
}
} elseif ($t === 'title') {
$q['marks']['title:'. (string)$v] = 1;
} elseif ($t === 'codex') {
$q['marks']['codex:'. (string)$v] = 1;
} elseif ($t === 'lore') {
$q['marks']['lore:'. (string)$v] = 1;
}
}
return [$blob, $q];
}

/** 投递给客户端的章节视图（新章解锁消息体，§8.1） */
function ch_delivered_view(array $c): array
{
return [
'id' => $c['id'], 'line' => $c['line'], 'stage' => (int)$c['stage'],
'title' => $c['title'], 'text' => $c['text'],
'hook' => $c['hook'], 'hooktxt' => $c['hooktxt'],
'bonus_txt' => ch_bonus_txt((array)$c['bonus']),
];
}

/**
* 投递引擎（在写事务内调用）：追认 → 日界滚动 → 逐线取「下一章」判定，
* 满足且日预算未尽则结算（发奖＋setstage＋计数），可连投多章（老玩家补课）。
* 返回 [新blob, delivered视图数组, 是否有任何变更]。
*/
function ch_deliver_locked(array $blob, int $now): array
{
$q = ch_quest_of($blob);
$before = json_encode([$q['status'], $q['marks'], $q['meta'], (int)($blob['cult']?? 0)]);
$q = ch_recognize($blob, $q);
$today = ch_day_key($now);
if (($q['meta']['day']?? '')!== $today) {
$q['meta']['day'] = $today;
$q['meta']['delivered'] = 0;
}
$budget = CH_DAILY_CAP - (int)$q['meta']['delivered'];
$delivered = [];
if ($budget > 0) {
foreach (array_keys(CH_LINES) as $line) {
while ($budget > 0) {
$next = (int)($q['status'][$line]?? 0) + 1;
$c = ch_chapter_at($line, $next);
if ($c === null) {
break; // 本线表内已无下一章（P1 主线止于 7，支线未落表）
}
if (!ch_conds_ok($blob, $q, (array)$c['cond'])) {
break;
}
[$blob, $q] = ch_grant($blob, $q, $c);
$q['status'][$line] = (int)$c['setstage'];
$q['meta']['delivered'] = (int)$q['meta']['delivered'] + 1;
$budget--;
$delivered[] = ch_delivered_view($c);
}
if ($budget <= 0) {
break;
}
}
}
$blob = ch_quest_put($blob, $q);
$changed = json_encode([$q['status'], $q['marks'], $q['meta'], (int)($blob['cult']?? 0)])!== $before;
return [$blob, $delivered, $changed];
}

/* ---------- 面板视图模型（status/open 共用，纯读） ---------- */

function ch_state_view(array $blob): array
{
$q = ch_quest_of($blob);
$lines = [];
foreach (CH_LINES as $key => $meta) {
$done = (int)($q['status'][$key]?? 0);
$chapters = [];
foreach (CH_CHAPTERS as $c) {
if ($c['line']!== $key) {
continue;
}
$st = 'locked';
$hints = [];
if ((int)$c['stage'] <= $done) {
$st = 'done';
} elseif ((int)$c['stage'] === $done + 1) {
$st = 'current';
foreach ((array)$c['cond'] as $k) {
$h = ch_cond_hint($blob, $q, (string)$k);
if ($h!== null) {
$hints[] = $h;
}
}
}
$chapters[] = [
'id' => $c['id'], 'stage' => (int)$c['stage'], 'title' => $c['title'],
'state' => $st, 'hints' => $hints,
'bonus_txt' => $st === 'done'? ch_bonus_txt((array)$c['bonus']): '',
];
}
$lines[$key] = [
'name' => $meta['name'], 'total' => (int)$meta['total'], 'done' => $done,
'in_table' => $chapters!== [], 'chapters' => $chapters,
];
}
// 落点：主线最近已投递章的 hook（无则为首章待接提示）
$hook = null;
$mainDone = (int)($q['status']['main']?? 0);
if ($mainDone >= 1) {
$c = ch_chapter_at('main', $mainDone);
if ($c!== null && (string)$c['hook']!== '') {
$hp = explode(':', (string)$c['hook']);
// P2：hook 完成态（客户端据此把付费/交谈类落点从「待办」切为「已完成」展示）
$hdone = false;
if ($hp[0] === 'npc' && isset(CH_NPCS[$hp[1] ?? '']['nodes'][$hp[2] ?? ''])) {
$hdone = !empty($q['marks'][CH_NPCS[$hp[1]]['nodes'][$hp[2]]['mark']]);
} elseif ($hp[0] === 'pay_stone') {
$hdone = !empty($q['marks'][(string)($hp[2] ?? '')]);
} elseif ($hp[0] === 'ritual_ce') {
$hdone = isset($blob['linggen']) && is_array($blob['linggen']) && !empty($blob['linggen']['ce_done']);
}
$hook = [
'hook' => $c['hook'], 'hooktxt' => $c['hooktxt'],
'kind' => $hp[0], 'npc' => ($hp[0] === 'npc')? ($hp[1]?? null): null,
'from_chapter' => $c['title'],
'done' => $hdone,
];
}
}
$codex = [];
$lore = [];
$titles = [];
foreach (array_keys($q['marks']) as $mk) {
if (strpos($mk, 'codex:') === 0) {
$id = substr($mk, 6);
if (isset(CH_CODEX[$id])) {
$codex[] = ['id' => $id, 'name' => CH_CODEX[$id][0], 'cat' => CH_CODEX[$id][1], 'desc' => CH_CODEX[$id][2]];
}
} elseif (strpos($mk, 'lore:') === 0) {
$id = substr($mk, 5);
if (isset(CH_LORE[$id])) {
$lore[] = ['id' => $id, 'title' => CH_LORE[$id][0], 'text' => CH_LORE[$id][1]];
}
} elseif (strpos($mk, 'title:') === 0) {
$id = substr($mk, 6);
$titles[] = ['id' => $id, 'name' => CH_TITLES[$id]?? $id];
}
}
$npcs = [];
foreach (CH_NPCS as $id => $n) {
$npcs[] = ['id' => $id, 'name' => $n['name'], 'place' => $n['place']];
}
return [
'enabled' => ch_enabled(),
'lines' => $lines,
'hook' => $hook,
'codex' => $codex, 'codex_count' => count($codex), 'codex_total' => CH_CODEX_TOTAL,
'lore' => $lore, 'lore_count' => count($lore), 'lore_total' => CH_LORE_TOTAL,
'titles' => $titles,
'exp_total' => (int)$q['meta']['exp_total'],
'delivered_today' => (int)$q['meta']['delivered'],
'daily_cap' => CH_DAILY_CAP,
'npcs' => $npcs,
'reading' => $q['meta']['reading'],
];
}

/* ---------- 存档读写与事务骨架（与 lg 同式，独立命名防重声明） ---------- */

function ch_get_blob($pdo, int $uid):?array
{
$st = $pdo->prepare('SELECT `blob` FROM saves WHERE user_id =? LIMIT 1');
$st->execute([$uid]);
$r = $st->fetch();
if (!$r) {
return null;
}
$d = json_decode((string)$r['blob'], true);
return is_array($d)? $d: null;
}
function ch_put_blob($pdo, int $uid, array $blob): void
{
$st = $pdo->prepare('UPDATE saves SET `blob` =?, version = version + 1, updated_at =? WHERE user_id =?');
$st->execute([json_encode($blob, JSON_UNESCAPED_UNICODE), time(), $uid]);
}

/** 在写事务内对存档做 $fn($blob): [?新blob, 附加返回] 变换 */
function ch_mutate(int $uid, callable $fn): array
{
for ($i = 0; $i < 3; $i++) {
try {
$pdo = db();
db_begin_write();
try {
$blob = db_lock_save($pdo, $uid);
if ($blob === null) {
db_rollback();
ch_fail('NO_SAVE', '请先同步一次存档再来翻剧情');
}
[$newBlob, $extra] = $fn($blob);
if ($newBlob!== null) {
ch_put_blob($pdo, $uid, $newBlob);
}
db_commit();
return ['ok' => true] + $extra;
} catch (ChapterFlowEx $e) {
db_rollback();
throw $e;
} catch (Throwable $e) {
db_rollback();
throw $e;
}
} catch (ChapterFlowEx $e) {
return ['ok' => false, 'err' => $e->cErr, 'msg' => $e->getMessage()];
} catch (Throwable $e) {
if (db_is_deadlock($e)) {
continue;
}
error_log('[fanren2] chapter: '. $e->getMessage());
return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
}
}
return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
}

/* ---------- 端点 ---------- */

/** GET /api/chapter/status —— 面板模型（纯读，不触发投递） */
function chapter_status(int $uid): array
{
try {
$pdo = db();
$blob = ch_get_blob($pdo, $uid);
if ($blob === null) {
return ['ok' => false, 'err' => 'NO_SAVE', 'msg' => '请先同步一次存档再来翻剧情'];
}
return ['ok' => true, 'state' => ch_state_view($blob)];
} catch (Throwable $e) {
error_log('[fanren2] chapter_status: '. $e->getMessage());
return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
}
}

/** POST /api/chapter/check —— 投递检查入口（5 触发点统一走此，服务端承载判定） */
function chapter_check(int $uid,?int $now = null): array
{
$now = $now?? time();
if (!ch_enabled()) {
return ['ok' => true, 'enabled' => false, 'delivered' => []];
}
$r = ch_mutate($uid, function (array $blob) use ($now, $uid) {
[$newBlob, $delivered, $changed] = ch_deliver_locked($blob, $now);
if ($delivered && function_exists('ac_log')) {
ac_log($uid, 'CHAPTER_DELIVER', ['ids' => array_column($delivered, 'id')]);
}
return [$changed? $newBlob: null, [
'enabled' => true, 'delivered' => $delivered,
'state' => ch_state_view($newBlob),
]];
});
return $r;
}

/** POST /api/chapter/open {id} —— 回看已投递章节（断点续看：返回落盘位置） */
function chapter_open(int $uid, string $id): array
{
try {
$pdo = db();
$blob = ch_get_blob($pdo, $uid);
if ($blob === null) {
return ['ok' => false, 'err' => 'NO_SAVE', 'msg' => '请先同步一次存档再来翻剧情'];
}
$c = ch_chapter_by_id($id);
if ($c === null) {
return ['ok' => false, 'err' => 'NO_CHAPTER', 'msg' => '章节不存在'];
}
$q = ch_quest_of($blob);
if ((int)($q['status'][$c['line']]?? 0) < (int)$c['stage']) {
return ['ok' => false, 'err' => 'NOT_DELIVERED', 'msg' => '这一章还没解锁'];
}
$v = ch_delivered_view($c);
$v['lines'] = explode("\n", (string)$c['text']);
return ['ok' => true, 'chapter' => $v, 'pos' => (int)($q['meta']['reading'][$id]?? 0)];
} catch (Throwable $e) {
error_log('[fanren2] chapter_open: '. $e->getMessage());
return ['ok' => false, 'err' => 'SERVER_ERROR', 'msg' => '服务端内部错误'];
}
}

/** POST /api/chapter/advance {id, pos} —— 回看断点落盘 */
function chapter_advance(int $uid, string $id, $pos): array
{
$pos = max(0, min(100, (int)$pos));
return ch_mutate($uid, function (array $blob) use ($id, $pos) {
$c = ch_chapter_by_id($id);
if ($c === null) {
ch_fail('NO_CHAPTER', '章节不存在');
}
$q = ch_quest_of($blob);
if ((int)($q['status'][$c['line']]?? 0) < (int)$c['stage']) {
ch_fail('NOT_DELIVERED', '这一章还没解锁');
}
$q['meta']['reading'][$id] = $pos;
return [ch_quest_put($blob, $q), ['pos' => $pos]];
});
}

/**
* 当前待办对话节点：扫已投递章的 hook（npc:<npc>:<node>），取最早一张其标记未写的。
* 返回 ['chapter'=>..., 'node'=>..., 'mark'=>...] 或 null。
*/
function ch_pending_node(array $q, string $npc):?array
{
foreach (CH_CHAPTERS as $c) {
if ((int)($q['status'][$c['line']]?? 0) < (int)$c['stage']) {
continue; // 只认已投递章的落点
}
$h = explode(':', (string)$c['hook']);
if (($h[0]?? '')!== 'npc' || ($h[1]?? '')!== $npc) {
continue;
}
$node = (string)($h[2]?? '');
$def = CH_NPCS[$npc]['nodes'][$node]?? null;
if ($def === null) {
continue;
}
if (!empty($q['marks'][$def['mark']])) {
continue; // 已写入，找下一个落点
}
return ['chapter' => $c, 'node' => $node, 'mark' => $def['mark'], 'lines' => $def['lines']];
}
return null;
}

/** POST /api/chapter/talk {npc} —— 寻 NPC 对话：写落点标记（once）→ 投递检查 */
function chapter_talk(int $uid, string $npc,?int $now = null): array
{
$now = $now?? time();
if (!isset(CH_NPCS[$npc])) {
return ['ok' => false, 'err' => 'NO_NPC', 'msg' => '青岚坊市没有这位'];
}
$def = CH_NPCS[$npc];
if (!ch_enabled()) {
return ['ok' => true, 'enabled' => false, 'npc' => ['id' => $npc, 'name' => $def['name'], 'place' => $def['place']],
'lines' => $def['root'], 'wrote_mark' => null, 'delivered' => []];
}
$r = ch_mutate($uid, function (array $blob) use ($npc, $def) {
$q = ch_quest_of($blob);
$q = ch_recognize($blob, $q);
$pend = ch_pending_node($q, $npc);
if ($pend!== null) {
$q['marks'][$pend['mark']] = 1;
return [ch_quest_put($blob, $q), [
'lines' => $pend['lines'], 'wrote_mark' => $pend['mark'],
]];
}
return [null, ['lines' => $def['root'], 'wrote_mark' => null]];
});
if (!$r['ok']) {
return $r;
}
$chk = chapter_check($uid, $now);
return [
'ok' => true, 'enabled' => true,
'npc' => ['id' => $npc, 'name' => $def['name'], 'place' => $def['place']],
'lines' => $r['lines'], 'wrote_mark' => $r['wrote_mark'],
'delivered' => $chk['delivered']?? [],
'state' => $chk['state']?? null,
];
}

/** POST /api/chapter/event {type} —— craft：打造计数+1 并置 first_craft；map：置 first_map。之后投递检查 */
function chapter_event(int $uid, string $type,?int $now = null): array
{
$now = $now?? time();
if (!in_array($type, ['craft', 'map'], true)) {
return ['ok' => false, 'err' => 'BAD_EVENT', 'msg' => '未知事件类型'];
}
if (!ch_enabled()) {
return ['ok' => true, 'enabled' => false, 'delivered' => []];
}
$r = ch_mutate($uid, function (array $blob) use ($type) {
$q = ch_quest_of($blob);
if ($type === 'craft') {
$q['meta']['craft'] = (int)$q['meta']['craft'] + 1; // 纯事件计数；档内 crafted 成品数由 ch_gong_count 取大追认，不双算
$q['marks']['first_craft'] = 1;
} else {
$q['marks']['first_map'] = 1;
}
return [ch_quest_put($blob, $q), []];
});
if (!$r['ok']) {
return $r;
}
$chk = chapter_check($uid, $now);
return ['ok' => true, 'enabled' => true, 'delivered' => $chk['delivered']?? [], 'state' => $chk['state']?? null];
}

/* ---------- P2：pay_stone 落点（§2.4 hook 类型，P2 启用） ---------- */

/** 当前待付的 pay_stone 落点：已投递章中 hook 形如 pay_stone:<n>:<mark> 且标记未写者（按章节表序首个） */
function ch_pending_pay(array $q):?array
{
foreach (CH_CHAPTERS as $c) {
if ((int)($q['status'][$c['line']]?? 0) < (int)$c['stage']) {
continue; // 只认已投递章的落点
}
$h = explode(':', (string)$c['hook']);
if (($h[0]?? '')!== 'pay_stone') {
continue;
}
if (!empty($q['marks'][(string)($h[2]?? '')])) {
continue; // 已付清
}
return ['chapter' => $c, 'cost' => (int)($h[1]?? 0), 'mark' => (string)($h[2]?? '')];
}
return null;
}

/** POST /api/chapter/pay —— 付当前待付 pay_stone 落点的灵石：事务内复核余额→扣费→写标记（once），之后投递检查 */
function chapter_pay(int $uid,?int $now = null): array
{
$now = $now?? time();
if (!ch_enabled()) {
return ['ok' => true, 'enabled' => false, 'paid' => false];
}
$r = ch_mutate($uid, function (array $blob) use ($uid) {
$q = ch_quest_of($blob);
$q = ch_recognize($blob, $q);
$pend = ch_pending_pay($q);
if ($pend === null) {
return [ch_quest_put($blob, $q), ['paid' => false, 'cost' => 0, 'mark' => null]];
}
$stones = (int)($blob['stones']?? 0);
if ($stones < $pend['cost']) {
ch_fail('NO_STONES', '灵石不足（需 ' . $pend['cost'] . '，现有 ' . $stones . '）');
}
$blob['stones'] = $stones - $pend['cost'];
$q['marks'][$pend['mark']] = 1;
if (function_exists('ac_log')) {
ac_log($uid, 'CHAPTER_PAY', ['cost' => $pend['cost'], 'mark' => $pend['mark']]);
}
return [ch_quest_put($blob, $q), ['paid' => true, 'cost' => $pend['cost'], 'mark' => $pend['mark']]];
});
if (!$r['ok']) {
return $r;
}
$chk = chapter_check($uid, $now);
return [
'ok' => true, 'enabled' => true,
'paid' => $r['paid'], 'cost' => $r['cost'], 'mark' => $r['mark'],
'delivered' => $chk['delivered']?? [],
'state' => $chk['state']?? null,
];
}
