<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use App\Helpers\DBHelper as DBHelper;
use App\Helpers\Tools as Tools;
use Illuminate\Support\Facades\Auth;
use Carbon\Carbon;

class ClassCardController extends Controller
{
    public function __construct()
    {
    }

    public function goBackLink()
    {
        return $_SERVER['HTTP_REFERER'] ?? '';
    }


    public function registeclassByPoint(Request $request, $point, $cardId)
    {
        $cardId = base64_decode($cardId);

        //每次都重新讀取當下的點數，不信任URL/連結裡可能過期的$point
        $card = DBHelper::getCard($cardId);
        if (!$card || $card['Points'] <= 0) {
            Log::warning("registeclassByPoint blocked: no points. cardId={$cardId}");
            $link = $this->goBackLink();
            print_r('<h3>此卡已無可用點數，請<a href="' . $link . '">回上頁</a></h3>');
            return;
        }

        if (DBHelper::isExpired($card)) {
            Log::warning("registeclassByPoint blocked: expired. cardId={$cardId}");
            $link = $this->goBackLink();
            print_r('<h3>此卡已逾期，無法蓋章，請<a href="' . $link . '">回上頁</a></h3>');
            return;
        }

        $totalClasses = (($card['Payment'] ?? null) == 500) ? 1 : 4;
        $consumeCount = count(DBHelper::getConsume($cardId));
        if ($consumeCount >= $totalClasses) {
            Log::warning("registeclassByPoint blocked: consume records full. cardId={$cardId}, consumes={$consumeCount}, total={$totalClasses}");
            $link = $this->goBackLink();
            print_r('<h3>此卡已使用完畢，請<a href="' . $link . '">回上頁</a></h3>');
            return;
        }

        //先檢查一天只能蓋一次
        $exist = DBHelper::isConsume($cardId);
        if ($exist) {
            Log::warning("registeclassByPoint blocked: already consumed today. cardId={$cardId}");
            $link = $this->goBackLink();
            print_r('<h3>今日已蓋章，請<a href="' . $link . '">回上頁</a></h3>');
            return;
        }

        //扣點數(compare-and-swap，避免連點/重複請求造成重複扣點與重複消費紀錄)
        $currentPoints = $card['Points'];
        $consumeDate = Carbon::now('Asia/Taipei')->format('Y-m-d');
        if (!DBHelper::tryConsumePoint($card, $currentPoints, $consumeDate)) {
            Log::warning("registeclassByPoint blocked: CAS conflict. cardId={$cardId}, expectedPoints={$currentPoints}");
            $link = $this->goBackLink();
            print_r('<h3>資料已被更新，請<a href="' . $link . '">回上頁</a>後重新整理再試</h3>');
            return;
        }

        Log::info("registeclassByPoint success. cardId={$cardId}, points {$currentPoints}->" . ($currentPoints - 1));
        //紀錄花費500 or 300
        DBHelper::insertConsumeToday($cardId, $currentPoints, $consumeDate);
        return redirect('classcard/show/' . base64_encode($cardId));
    }

    public function extendCard(Request $request)
    {
        $userId = $request->userId;
        $cardId = $request->cardId;
        $cardId = base64_decode($cardId);
        Log::info("extendCard({$userId},cardId={$cardId})");

        //是不是有需展期的卡片
        $card = DBHelper::getCard($cardId);
        if (!DBHelper::isExpired($card)) {
            $link = $this->goBackLink();
            print_r('<h3>無資料或此卡尚未逾期，請<a href="' . $link . '">回上頁</a></h3>');
            return;
        }

        DBHelper::extendCard($cardId);
        return redirect('classcard/show/' . base64_encode($cardId));
    }


    public function buyClassCard(Request $request)
    {
        $userId = $request->userId;
        $point = $request->point; //1 or 4

        //是不是還有未使用的卡片
        $card = DBHelper::getValidCard($userId);
        if ($card) {
            return redirect('classcard/show/' . base64_encode($card['CardID']));
        }
        if ($userId==null || $userId=="null") {
            $link = $this->goBackLink();
            print_r('<h3>無使用者資訊，請<a href="' . $link . '">回上頁</a></h3>');
            return;
        }
        $cardId = DBHelper::buyNewCard($userId, $point);
        Log::info("buyClassCard({$cardId}, {$point})");
        return redirect('classcard/show/' . base64_encode($cardId));
    }

    public function buyClassCardPost(Request $request)
    {
        $userId = $request->userId;
        $point = $request->point; //1 or 4
        $buycardPass = strtolower(trim($request->buycardPass));

        if ($userId==null || $userId=="null") {
            $link = $this->goBackLink();
            print_r('<h3>無使用者資訊，請<a href="' . $link . '">回上頁</a></h3>');
            return;
        }

        if($buycardPass=='') {
          $link = $this->goBackLink();
          print_r('<h3>需輸入買卡密碼，請洽工作人員<a href="' . $link . '">回上頁</a></h3>');
          return;
        }

        if($buycardPass != Tools::getBuyCardPassword() && $buycardPass != config('line.buy_newcard_pass')) {
          $link = $this->goBackLink();
          print_r('<h3>買卡密碼不正確，請洽工作人員<a href="' . $link . '">回上頁</a></h3>');
          return;
        }


        //是不是還有未使用的卡片
        $card = DBHelper::getValidCard($userId);
        if ($card) {
            return redirect('classcard/show/' . base64_encode($card['CardID']));
        }
        $cardId = DBHelper::buyNewCard($userId, $point);
        Log::info("buyClassCard({$cardId}, {$point})");
        return redirect('classcard/show/' . base64_encode($cardId));
    }

    public function buyNewCardView(Request $request) {
      return view("buynewcard")->with('userId', $request->userId);
    }

    public function buyForUserView()
    {
        return view('buycardbyname', ['candidates' => []]);
    }

    public function buyForUser(Request $request)
    {
        $fullName = trim((string) $request->input('fullName'));
        $point = (int) $request->input('point');
        $dailyPassword = trim((string) $request->input('dailyPassword'));

        if (!in_array($point, [1, 4], true)) {
            return back()->withInput($request->except('dailyPassword'))
                ->with('warning', '請選擇單堂或四堂課卡。');
        }

        if (!preg_match('/^[\x{3400}-\x{9FFF}·．•]{2,20}$/u', $fullName)) {
            return back()->withInput($request->except('dailyPassword'))
                ->with('warning', '請輸入 2 至 20 字的中文全名。');
        }

        if ($dailyPassword === '' || !hash_equals((string) Tools::getBuyCardPassword(), $dailyPassword)) {
            return back()->withInput($request->except('dailyPassword'))
                ->with('warning', '今日密碼不正確，請洽工作人員。');
        }

        $candidates = DBHelper::getUsersByUserName($fullName);
        if ($candidates->count() === 0) {
            return back()->withInput($request->except('dailyPassword'))
                ->with('warning', '查無此中文全名，請先確認會員資料。');
        }

        $selectedUserId = (string) $request->input('selectedUserId');
        $selectedUser = null;
        if ($selectedUserId !== '') {
            $selectedUser = $candidates->first(function ($candidate) use ($selectedUserId) {
                return (string) $candidate['UserID'] === $selectedUserId;
            });
            if (!$selectedUser) {
                return back()->withInput($request->except('dailyPassword'))
                    ->with('warning', '選擇的學員與中文全名不符，請重新確認。');
            }
        } elseif ($candidates->count() === 1) {
            $selectedUser = $candidates->first();
        } else {
            return view('buycardbyname', [
                'candidates' => $candidates,
                'warning' => '找到多位同名學員，請選擇正確的人並重新輸入今日密碼。',
                'fullName' => $fullName,
                'point' => $point,
            ]);
        }

        $userId = $selectedUser['UserID'];
        $card = DBHelper::getValidCard($userId);
        if ($card) {
            return redirect('classcard/show/' . base64_encode($card['CardID']))
                ->with('warning', $fullName . ' 已有可用課卡，未重複購買。');
        }

        $cardId = DBHelper::buyNewCard($userId, $point, 'staff_purchase_by_name');
        Log::info("buyForUser success. userId={$userId}, cardId={$cardId}, points={$point}");

        return redirect('classcard/show/' . base64_encode($cardId))
            ->with('status', '已為 ' . $fullName . ' 購買' . ($point === 1 ? '單堂' : '四堂') . '課卡。');
    }

    public function buyCardPass() {
      if (Auth::check()) {
        //echo '<H3>購卡密碼是['. Tools::getBuyCardPassword() .']</H3>';
        return view("classcardpass")->with('pass', Tools::getBuyCardPassword());
      } else {
        return redirect('login');
      }

    }

    public function buyCardPassTomorrow() {
      if (Auth::check()) {
        return view('classcardpass-tomorrow')->with('pass', Tools::getTomorrowBuyCardPassword());
      }
      return redirect('login');
    }

    /**
     * LINE Pay 收款成功導向：不驗證購卡密碼，依 orderId 完成開卡並導向課卡頁。
     *
     * 整合方式：
     * 1. 發送 LINE Pay Request API 時，confirmUrl 設為此頁網址並帶上 orderId，例如：
     *    confirmUrl = route('classcard.linepay.confirm') . '?orderId=' . $orderId
     *    或由 LINE Pay 回傳 orderId 時使用同一 orderId。
     * 2. 在導向使用者至 LINE Pay 付款前，先將訂單存入 cache，例如：
     *    Cache::put('linepay_order_' . $orderId, ['userId' => $userId, 'point' => $point], 600);
     * 3. 使用者付款成功後會被導回此頁，此方法以 orderId 自 cache 取出 userId、point，略過購卡密碼後開卡並導向課卡顯示頁。
     */
    public function linePayConfirm(Request $request)
    {
        $orderId = $request->query('orderId');
        $transactionId = $request->query('transactionId');

        if (empty($orderId)) {
            $link = url('line');
            print_r('<h3>無效的訂單資訊，請<a href="' . $link . '">回首頁</a></h3>');
            return;
        }

        $key = 'linepay_order_' . $orderId;
        $order = Cache::get($key);
        if (!$order || empty($order['userId']) || empty($order['point'])) {
            $link = url('line');
            print_r('<h3>訂單已過期或無效，請<a href="' . $link . '">回首頁</a></h3>');
            return;
        }

        $userId = $order['userId'];
        $point = (int) $order['point'];

        if ($userId === null || $userId === 'null') {
            $link = url('line');
            print_r('<h3>無使用者資訊，請<a href="' . $link . '">回首頁</a></h3>');
            return;
        }

        // 與 buyClassCardPost 相同：已有未使用卡則不買
        $card = DBHelper::getValidCard($userId);
        if ($card) {
            Cache::forget($key);
            return redirect('classcard/show/' . base64_encode($card['CardID']));
        }

        $cardId = DBHelper::buyNewCard($userId, $point);
        Log::info("linePayConfirm orderId={$orderId}, buyClassCard({$cardId}, {$point})");
        Cache::forget($key);

        return redirect('classcard/show/' . base64_encode($cardId));
    }


    public function showClassCard(Request $request, $cardId)
    {
        $stderr = fn ($msg) => Log::channel('stderr')->info('[showClassCard] ' . $msg);
        $stderr('start cardId(encoded)=' . $cardId);

        $cardId = base64_decode($cardId);
        $stderr('decoded cardId=' . $cardId);

        $card = DBHelper::getCard($cardId);
        if (!$card) {
            $stderr('getCard null');
            $link = $this->goBackLink();
            print_r('<h3>無此課卡，請<a href="' . $link . '">回上頁</a></h3>');
            return;
        }
        $stderr('card found CardID=' . ($card['CardID'] ?? '?'));

        // 僅允許查看本人課卡，避免登入後看到他人卡片（異常 case 卡號 20260019）
        $currentUserId = $request->cookie('userId');
        $cardUserId = $card['UserID'] ?? null;
        if ($currentUserId !== null && $cardUserId !== null && (string) $cardUserId !== (string) $currentUserId) {
            Log::warning("showClassCard 非本人課卡 cardId={$cardId} cardUser={$cardUserId} currentUser={$currentUserId}");
            $stderr("ownership mismatch cardUser={$cardUserId} currentUser={$currentUserId}");
            $myCard = DBHelper::getValidCardNoMatter($currentUserId);
            if ($myCard) {
                return redirect('classcard/show/' . base64_encode($myCard['CardID']));
            }
            return redirect()->route('buy.newcard', ['userId' => $currentUserId]);
        }

        $debugConsumeCount = null;
        $debugCardPoints = null;
        $debugTotalClasses = null;
        if ($request->query('debug')) {
            try {
                $consumes = DBHelper::getConsume($cardId);
                $debugConsumeCount = count($consumes);
                $stderr('getConsume count=' . $debugConsumeCount);
                $debugCardPoints = $card['Points'] ?? null;
                $debugTotalClasses = (($card['Payment'] ?? null) == 500) ? 1 : 4;
                $stderr('card Points=' . ($debugCardPoints ?? 'null') . ', total=' . ($debugTotalClasses ?? 'null'));
            } catch (\Throwable $e) {
                Log::channel('stderr')->error('[showClassCard] getConsume error: ' . $e->getMessage());
                Log::channel('stderr')->error((string) $e);
                throw $e;
            }
        }

        $stderr('returning view');
        Log::info("showClassCard({$cardId})");
        return view('classcard', [
            'card' => $card,
            'debugConsumeCount' => $debugConsumeCount,
            'debugCardPoints' => $debugCardPoints,
            'debugTotalClasses' => $debugTotalClasses,
        ]);
    }

    public function showClassHistory($userId, $index)
    {
        $arr = DBHelper::getUserHistory($userId);
        Log::info("showClassHistory({$userId},index={$index}) data={$arr} ");
        if (count($arr) == 0) {
            $link = $this->goBackLink();
            print_r('<h3>無上課紀錄，請<a href="' . $link . '">回上頁</a></h3>');
            return;
        }

        if ($index >= sizeof($arr)) $index = sizeof($arr) - 1;
        return view('classhistory', [
            'card' => $arr[$index],
            'index' => $index
        ]);
    }

    public function showClassHistoryByCookie()
    {
        $userId = null;
        if (isset($_COOKIE["userId"])) {
            $userId = $_COOKIE["userId"];
        } else {
            return app('App\Http\Controllers\LoginController')->pageLine();
        }
        return $this->showClassHistory($userId, 0);
    }


}
