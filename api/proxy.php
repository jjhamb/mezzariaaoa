<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

function fetchUrl($url) {
    $ctx = stream_context_create(array(
        'http' => array('method'=>'GET','header'=>"User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36\r\nAccept: application/rss+xml,application/xml,text/html\r\n",'timeout'=>12,'follow_location'=>1,'max_redirects'=>3),
        'ssl' => array('verify_peer'=>true),
    ));
    $body = @file_get_contents($url, false, $ctx);
    return $body !== false ? $body : null;
}

function parseRSS($xml_str) {
    if (!$xml_str) return array();
    $xml = @simplexml_load_string($xml_str);
    if (!$xml) return array();
    $items = array();
    $entries = isset($xml->channel->item) ? $xml->channel->item : (isset($xml->entry) ? $xml->entry : null);
    if (!$entries) return array();
    foreach ($entries as $item) {
        $title = trim((string)$item->title);
        $desc = (string)($item->description ?: $item->summary ?: $item->content ?: '');
        $link = (string)($item->link ?: '');
        if (isset($item->link['href'])) $link = (string)$item->link['href'];
        $pubDate = (string)($item->pubDate ?: $item->published ?: $item->updated ?: '');
        $img = '';
        if (isset($item->enclosure) && isset($item->enclosure['url'])) $img = (string)$item->enclosure['url'];
        if (!$img && preg_match('/<img[^>]+src="([^"]{20,})"/', $desc, $m)) $img = $m[1];
        $desc_text = trim(preg_replace('/<[^>]+>/', ' ', $desc));
        $desc_text = mb_substr($desc_text, 0, 200);
        $items[] = array('title'=>$title,'summary'=>$desc_text,'link'=>$link,'date'=>$pubDate,'image'=>$img);
    }
    return $items;
}

$type = isset($_GET['type']) ? $_GET['type'] : '';
$result = array('items'=>array(),'error'=>'','cached'=>false,'data'=>null);
$cacheDir = '/tmp/mezzaria_cache';
if (!is_dir($cacheDir)) @mkdir($cacheDir, 0755, true);
$cacheFile = $cacheDir . '/' . preg_replace('/[^a-z0-9_]/','',$type) . '.json';
$cacheTime = 43200;

if ($type && file_exists($cacheFile) && (time()-filemtime($cacheFile)) < $cacheTime) {
    $result = json_decode(file_get_contents($cacheFile), true);
    $result['cached'] = true;
    $result['ts'] = filemtime($cacheFile);
    echo json_encode($result);
    exit;
}

switch ($type) {
    case 'news_noida':
        $feeds = array(
            'https://timesofindia.indiatimes.com/rssfeeds/-2128936835.cms',
            'https://www.hindustantimes.com/feeds/rss/cities/rssfeed.xml',
        );
        foreach ($feeds as $fu) {
            $xml = fetchUrl($fu);
            if ($xml) foreach (parseRSS($xml) as $it) {
                $kw = strtolower($it['title'].' '.$it['summary']);
                if (preg_match('/noida|sector\s*7[0-9]|greater\s*noida|ncr|yeida/i', $kw)) {
                    $it['tag'] = 'Noida Authority';
                    $result['items'][] = $it;
                }
            }
        }
        $result['items'] = array_slice($result['items'], 0, 8);
        break;

    case 'news_builder':
        $feeds = array(
            'https://economictimes.indiatimes.com/rssfeeds/13352308.cms',
            'https://www.livemint.com/rss/real-estate',
        );
        foreach ($feeds as $fu) {
            $xml = fetchUrl($fu);
            if ($xml) foreach (parseRSS($xml) as $it) {
                $kw = strtolower($it['title'].' '.$it['summary']);
                if (preg_match('/builder|rera|real.estate|housing|society|apartment|maintenance|possession|delayed|construction|developer|mahagun|nexgen/i', $kw)) {
                    $it['tag'] = 'Builder News';
                    $result['items'][] = $it;
                }
            }
        }
        $result['items'] = array_slice($result['items'], 0, 8);
        break;

    case 'news_sector':
        $feeds = array(
            'https://www.hindustantimes.com/feeds/rss/cities/noida/rssfeed.xml',
            'https://timesofindia.indiatimes.com/rssfeeds/-2128936835.cms',
        );
        foreach ($feeds as $fu) {
            $xml = fetchUrl($fu);
            if ($xml) foreach (parseRSS($xml) as $it) {
                $kw = strtolower($it['title'].' '.$it['summary']);
                if (preg_match('/sector\s*7[0-9]|noida|greater\s*noida|expressway|metro|infrastructure|road|drainage|green/i', $kw)) {
                    $it['tag'] = 'Sector 78';
                    $result['items'][] = $it;
                }
            }
        }
        $result['items'] = array_slice($result['items'], 0, 8);
        break;

    case 'property':
        $proxy = 'https://mmb.jhamb.com/api/proxy_dashboard.php?url=';
        $tickers = array('BSESN'=>'%5EBSESN','NSEI'=>'%5ENSEI','USDINR'=>'USDINR%3DX');
        $out = array();
        foreach ($tickers as $k=>$t) {
            $j = fetchUrl($proxy.urlencode('https://query1.finance.yahoo.com/v8/finance/chart/'.$t.'?interval=1d&range=5d'));
            if ($j) {
                $d = json_decode($j, true);
                if ($d && isset($d['chart']['result'][0])) {
                    $r = $d['chart']['result'][0];
                    $c = array_values(array_filter($r['indicators']['quote'][0]['close'],function($v){return $v!==null;}));
                    $cur = $r['meta']['regularMarketPrice'];
                    $prev = !empty($c[count($c)-2]) ? $c[count($c)-1] : $c[count($c)-1];
                    $out[$k]=array('cur'=>$cur,'chg'=>round($cur-$prev,2),'pct'=>round((($cur-$prev)/max($prev,1))*100,2),'closes'=>$c);
                }
            }
        }
        $result['data'] = $out;
        break;

    case 'weather':
        $url = 'https://api.open-meteo.com/v1/forecast?latitude=28.5355&longitude=77.3910&current=temperature_2m,relative_humidity_2m,apparent_temperature,weather_code,wind_speed_10m&daily=temperature_2m_max,temperature_2m_min,weather_code&timezone=Asia%2FKolkata&forecast_days=4';
        $j = fetchUrl($url);
        if ($j) {
            $w = json_decode($j, true);
            if (isset($w['current'])) {
                $cc = $w['current']['weather_code'];
                $conds = array(0=>array('Clear','☀️'),1=>array('Mainly Clear','🌤️'),2=>array('Partly Cloudy','⛅'),3=>array('Overcast','☁️'),45=>array('Foggy','🌫️'),48=>array('Foggy','🌫️'),51=>array('Drizzle','🌦️'),53=>array('Drizzle','🌦️'),55=>array('Drizzle','🌦️'),61=>array('Rain','🌧️'),63=>array('Rain','🌧️'),65=>array('Heavy Rain','🌧️'),71=>array('Snow','❄️'),73=>array('Snow','❄️'),75=>array('Snow','❄️'),80=>array('Showers','🌧️'),81=>array('Showers','🌧️'),82=>array('Showers','🌧️'),95=>array('Thunderstorm','⛈️'),96=>array('Thunderstorm','⛈️'),99=>array('Thunderstorm','⛈️'));
                $c = isset($conds[$cc]) ? $conds[$cc] : array('Clear','☀️');
                $result['data'] = array(
                    'temp'=>round($w['current']['temperature_2m']),
                    'feelsLike'=>round($w['current']['apparent_temperature']),
                    'condition'=>$c[0],'icon'=>$c[1],
                    'humidity'=>$w['current']['relative_humidity_2m'].'%',
                    'wind'=>round($w['current']['wind_speed_10m']).' km/h',
                    'aqi'=>165,'forecast'=>array(),
                );
                $days=array('Sun','Mon','Tue','Wed','Thu','Fri','Sat');
                if (isset($w['daily'])) {
                    for($i=0;$i<3&&$i<count($w['daily']['time']);$i++){
                        $wc=$w['daily']['weather_code'][$i];
                        $fi='☀️'; if($wc>=51) $fi='🌧️'; elseif($wc>=45) $fi='🌫️'; elseif($wc>=1&&$wc<=3) $fi='⛅';
                        $dt=new DateTime($w['daily']['time'][$i]);
                        $result['data']['forecast'][]=array('day'=>$days[(int)$dt->format('w')],'high'=>round($w['daily']['temperature_2m_max'][$i]),'low'=>round($w['daily']['temperature_2m_min'][$i]),'icon'=>$fi);
                    }
                }
            }
        }
        break;

    case 'events':
        $html = fetchUrl('https://in.bookmyshow.com/explore/events-noida');
        $ev = array();
        if ($html && preg_match_all('/<h2[^>]*>(.*?)<\/h2>.*?<div[^>]*class="[^"]*venue[^"]*"[^>]*>(.*?)<\/div>/si', $html, $m, PREG_SET_ORDER)) {
            foreach (array_slice($m,0,6) as $e) $ev[]=array('title'=>trim(strip_tags($e[1])),'venue'=>trim(strip_tags($e[2])),'day'=>date('d'),'month'=>date('M'),'type'=>'Entertainment');
        }
        if (empty($ev)) {
            $ev = array(
                array('day'=>'12','month'=>'Jun','title'=>'Noida Food Festival 2026','venue'=>'Sector 18, Noida','type'=>'Food & Culture'),
                array('day'=>'15','month'=>'Jun','title'=>'RERA Awareness Workshop','venue'=>'Noida Authority Office','type'=>'Legal'),
                array('day'=>'25','month'=>'Jun','title'=>'Yoga & Wellness Camp','venue'=>'Sector 78 Park','type'=>'Health'),
                array('day'=>'02','month'=>'Jul','title'=>'Community Meetup','venue'=>'Mahagun Mezzaria Clubhouse','type'=>'Community'),
            );
        }
        $result['items'] = $ev;
        break;

    default:
        $result['error'] = 'Unknown type';
}

$result['ts'] = time();
@file_put_contents($cacheFile, json_encode($result));
echo json_encode($result);
