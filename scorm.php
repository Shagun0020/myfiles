  function build_scorm_package_from_array(array $topics, $coursename, $passing_score = null)
  {
    // Use the passed-in value if provided, else get from config, else use 70
    $passing_score = $passing_score ?? (get_config('local_haccgen', 'passing_score') ?? 70);

    $tempDir = sys_get_temp_dir() . '/scorm_' . uniqid();
    mkdir($tempDir);


    // ── 1. Save SCORM API Wrapper ──
    $apiWrapperSrc = __DIR__ . '/SCORM_12_APIWrapper.js';
    if (!file_exists($apiWrapperSrc)) {
      throw new Exception("SCORM_12_APIWrapper.js not found next to this script");
    }
    copy($apiWrapperSrc, "$tempDir/SCORM_12_APIWrapper.js");

    $itemsXml  = '';
    $resXml    = '';
    $itemCount = 1;
    $pageFiles = [];

    foreach ($topics as $tIndex => $topic) {
      if (!empty($topic['subtopics'])) {
        foreach ($topic['subtopics'] as $sIndex => $sub) {
          $pageFiles[] = "topic{$tIndex}_sub{$sIndex}.html";
        }
      }
      if (!empty($topic['quiz'])) {
        $pageFiles[] = "topic{$tIndex}_quiz.html";
      }
    }

    $pageCounter = 0;
    foreach ($topics as $tIndex => $topic) {
      $modId = "item" . $itemCount++;
      $itemsXml .= "<item identifier=\"$modId\" identifierref=\"$modId\"><title>"
        . htmlspecialchars($topic['title']) . "</title>";

      // Subtopics
      if (!empty($topic['subtopics'])) {
        foreach ($topic['subtopics'] as $sIndex => $sub) {
          $subId    = $modId . "_sub" . $sIndex;
          $filename = $pageFiles[$pageCounter];
          $htmlPath = "$tempDir/$filename";

          $bodyHtml = !empty($sub['content_html'])
            ? $sub['content_html']
            : (!empty($sub['content']['text']) ? $sub['content']['text'] : '');

          $prev = $pageFiles[$pageCounter - 1] ?? null;
          $next = $pageFiles[$pageCounter + 1] ?? null;

          file_put_contents(
            $htmlPath,
            wrap_html_with_nav_scorm($sub['title'], $bodyHtml, $prev, $next, $topics, $filename, false, $passing_score)
          );

          $itemsXml .= "<item identifier=\"$subId\" identifierref=\"$subId\"><title>"
            . htmlspecialchars($sub['title']) . "</title></item>";

          $resXml .= "<resource identifier=\"$subId\" type=\"webcontent\" adlcp:scormtype=\"sco\" href=\"$filename\">"
            . "<file href=\"$filename\"/><file href=\"SCORM_12_APIWrapper.js\"/></resource>";

          $pageCounter++;
        }
      }

      // Quiz
      if (!empty($topic['quiz'])) {
        $quizId  = $modId . "_quiz";
        $filename = $pageFiles[$pageCounter];
        $htmlPath = "$tempDir/$filename";

        $quizHtml = render_quiz_html($topic['quiz'], $passing_score);
        $prev = $pageFiles[$pageCounter - 1] ?? null;
        $next = $pageFiles[$pageCounter + 1] ?? null;

        file_put_contents(
          $htmlPath,
          wrap_html_with_nav_scorm($topic['quiz']['quiz_title'] ?? 'Quiz', $quizHtml, $prev, $next, $topics, $filename, true, $passing_score)
        );

        $itemsXml .= "<item identifier=\"$quizId\" identifierref=\"$quizId\"><title>"
          . htmlspecialchars($topic['quiz']['quiz_title'] ?? 'Quiz') . "</title></item>";

        $resXml .= "<resource identifier=\"$quizId\" type=\"webcontent\" adlcp:scormtype=\"sco\" href=\"$filename\">"
          . "<file href=\"$filename\"/><file href=\"SCORM_12_APIWrapper.js\"/></resource>";

        $pageCounter++;
      }

      $itemsXml .= "</item>";
    }

    // ── Manifest ──
    $manifest = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<manifest identifier="{$coursename}_scorm" version="1.2"
 xmlns="http://www.imsproject.org/xsd/imscp_rootv1p1p2"
 xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_rootv1p2"
 xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
 xsi:schemaLocation="http://www.imsproject.org/xsd/imscp_rootv1p1p2
  http://www.imsglobal.org/xsd/imscp_rootv1p1p2.xsd
  http://www.adlnet.org/xsd/adlcp_rootv1p2
  http://www.adlnet.org/xsd/adlcp_rootv1p2.xsd">
  <organizations default="org1">
    <organization identifier="org1" structure="hierarchical">
      <title>{$coursename}</title>
      $itemsXml
    </organization>
  </organizations>
  <resources>
    $resXml
  </resources>
</manifest>
XML;

    file_put_contents("$tempDir/imsmanifest.xml", $manifest);

    // ── Zip ──
    $zipPath = $tempDir . '.zip';
    $zip = new ZipArchive();
    $zip->open($zipPath, ZipArchive::CREATE);
    $it = new RecursiveIteratorIterator(
      new RecursiveDirectoryIterator($tempDir),
      RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $file) {
      if ($file->isDir()) continue;
      $zip->addFile($file, substr($file, strlen($tempDir) + 1));
    }
    $zip->close();

    return $zipPath;
  }

  /**
   * Inject SCORM API calls with dynamic passing score
   */
  function wrap_html_with_nav_scorm($title, $body, $prevFile, $nextFile, $topics, $currentFile, $isQuiz = false, $passing_score = 70)
  {
    $core = wrap_html_with_nav($title, $body, $prevFile, $nextFile, $topics, $currentFile);
    $safePassing = json_encode((int)$passing_score);
    error_log("Passing score for '$title': $safePassing");

    $scormJs = <<<JS
<script src="SCORM_12_APIWrapper.js"></script>
<script>
const PASSING_SCORE = {$safePassing};

document.addEventListener('DOMContentLoaded', function () {
    doLMSInitialize();
    doLMSSetValue('cmi.core.lesson_status', 'completed');
    doLMSCommit();
});

function reportScore(score){
    doLMSSetValue('cmi.core.score.raw', score);
    doLMSSetValue('cmi.core.lesson_status', score >= PASSING_SCORE ? 'passed' : 'failed');
    doLMSCommit();
}

window.addEventListener('beforeunload', function () {
    doLMSCommit();
    doLMSFinish();
});
</script>
JS;

    return str_replace('</body>', $scormJs . "\n</body>", $core);
  }

  /**
   * Render quiz HTML with dynamic passing score
   */
  function render_quiz_html(array $quiz, $passing_score = 70)
  {
    $out  = '';
    $title = htmlspecialchars($quiz['quiz_title'] ?? 'Quiz');
    $instr = htmlspecialchars($quiz['instructions'] ?? '');
    $total = count($quiz['questions'] ?? []);
    $safePassing = json_encode((int)$passing_score);
    $safeTitleJs = json_encode($title);

    $out .= "<h2>$title</h2>";
    if ($instr) $out .= "<p>$instr</p>";

    if (!empty($quiz['questions'])) {
      $out .= "<div id='progressContainer'><div id='progressWrap'><div id='progressBar'></div></div></div>";
      $out .= '<form id="quizForm">';
      foreach ($quiz['questions'] as $idx => $q) {
        $qid = 'q' . $idx;
        $qtext = htmlspecialchars($q['question']);
        $answer = htmlspecialchars(strtoupper($q['correct_answer'] ?? ''));
        $ex = htmlspecialchars($q['explanation'] ?? '');
        $letters = range('A', 'Z');
        $out .= "<div class='question' data-answer=\"$answer\"><p><strong>Q" . ($idx + 1) . ":</strong> $qtext</p>";
        if (!empty($q['options'])) {
          foreach ($q['options'] as $optIdx => $opt) {
            $letter = $letters[$optIdx];
            $optEsc = htmlspecialchars($opt);
            $out .= "<label class='option-label'><input type='radio' name='$qid' value='$letter'>
                        <span class='option-letter'>$letter.</span><span class='option-text'>$optEsc</span></label><br>";
          }
        }
        $out .= "<div class='answer' style='display:none;color:#155724;background:#d4edda;border:1px solid #c3e6cb;
                padding:8px;margin-top:8px;'>Correct Answer: $answer<br>$ex</div></div>";
      }
      $out .= '<button type="button" id="submitBtn">Submit Quiz</button></form>';
      $out .= "<div id='summary' style='display:none;margin-top:20px;'><h3>Quiz Summary</h3><p id='score'></p></div>";
    }

    $out .= <<<JS
<script>
(function(){
const PASSING_SCORE = {$safePassing};
const totalQuestions = {$total};
const quizTitle = {$safeTitleJs};
document.addEventListener('change', function(e){
    if (e.target.matches('input[type="radio"]')) updateProgress();
});
function updateProgress(){
    const answered = document.querySelectorAll('.question input[type="radio"]:checked').length;
    const percent = totalQuestions ? (answered / totalQuestions) * 100 : 0;
    document.getElementById('progressBar').style.width = percent + '%';
}
const submitBtn = document.getElementById('submitBtn');
if(submitBtn){
submitBtn.addEventListener('click', function(){
    let correctCount = 0;
    document.querySelectorAll('.question').forEach(function(q){
        const correct = (q.dataset.answer || '').toUpperCase();
        const selected = q.querySelector('input[type="radio"]:checked');
        const answerBox = q.querySelector('.answer');
        if (answerBox) answerBox.style.display = 'block';
        if (selected && (selected.value || '').toUpperCase() === correct) correctCount++;
    });
    const percent = totalQuestions ? Math.round((correctCount / totalQuestions) * 100) : 0;
    document.getElementById('score').textContent = 'You scored ' + percent + '%';
    document.getElementById('summary').style.display = 'block';
    try{
        doLMSSetValue('cmi.core.score.raw', percent);
        doLMSSetValue('cmi.core.lesson_status', percent >= PASSING_SCORE ? 'passed' : 'failed');
        doLMSCommit();
    }catch(e){console.warn('SCORM write failed', e);}
});
}
updateProgress();
})();
</script>
JS;
    return $out;
  }
  function wrap_html_with_nav($title, $body, $prevFile, $nextFile, $topics, $currentFile)
  {
    // Sidebar menu
    $menuHtml = '<nav id="sidebar" class="sidebar">';
    $menuHtml .= '<button id="closeSidebar" class="close-btn" aria-label="Close sidebar">&times;</button>';

    foreach ($topics as $tIndex => $topic) {
      $hasChildren = !empty($topic['subtopics']) || !empty($topic['quiz']);
      $topicId = "topic{$tIndex}";

      // Decide if this topic should be initially open because one of its children is the current file
      $isTopicActive = false;
      if (!empty($topic['subtopics'])) {
        foreach ($topic['subtopics'] as $sIndex => $sub) {
          $file = "topic{$tIndex}_sub{$sIndex}.html";
          if ($file === $currentFile) {
            $isTopicActive = true;
            break;
          }
        }
      }
      if (!$isTopicActive && !empty($topic['quiz'])) {
        $quizFile = "topic{$tIndex}_quiz.html";
        if ($quizFile === $currentFile) $isTopicActive = true;
      }

      // Topic block + header (header is clickable only if there are children)
      $menuHtml .= '<div class="topic-block">';
      if ($hasChildren) {
        // add data-toggle and aria-expanded for accessibility
        $menuHtml .= '<div class="topic-header' . ($isTopicActive ? ' active' : '') . '" tabindex="0" role="button" aria-expanded="' . ($isTopicActive ? 'true' : 'false') . '" data-toggle="' . $topicId . '">'
          . htmlspecialchars($topic['title'])
          . '<span class="caret" aria-hidden="true"></span></div>';
      } else {
        // plain header (no collapse)
        $menuHtml .= '<div class="topic-header no-children">' . htmlspecialchars($topic['title']) . '</div>';
      }

      // sublist
      if ($hasChildren) {
        $menuHtml .= '<ul id="' . $topicId . '" class="topic-sublist collapsible' . ($isTopicActive ? ' open' : '') . '">';
        if (!empty($topic['subtopics'])) {
          foreach ($topic['subtopics'] as $sIndex => $sub) {
            $file   = "topic{$tIndex}_sub{$sIndex}.html";
            $active = ($file === $currentFile) ? 'active' : '';
            $menuHtml .= "<li><a class='sub-card $active' href='$file'>" .
              htmlspecialchars($sub['title']) . "</a></li>";
          }
        }
        if (!empty($topic['quiz'])) {
          $file   = "topic{$tIndex}_quiz.html";
          $active = ($file === $currentFile) ? 'active' : '';
          $menuHtml .= "<li><a class='sub-card $active' href='$file'>" .
            htmlspecialchars($topic['quiz']['quiz_title'] ?? 'Quiz') . "</a></li>";
        }
        $menuHtml .= '</ul>';
      }

      $menuHtml .= '</div>';
    }

    $menuHtml .= '</nav>';

    // Build Prev/Next buttons safely
    $prevHtml = $prevFile
      ? '<a class="btn prev" href="' . htmlspecialchars($prevFile) . '">&laquo;</a>'
      : '';
    $nextHtml = $nextFile
      ? '<a class="btn next" href="' . htmlspecialchars($nextFile) . '">&raquo;</a>'
      : '';

    $safeTitle = htmlspecialchars($title);

    return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>{$safeTitle}</title>
<style>
:root { --sidebar-width: 260px; }
* { box-sizing: border-box; font-family: Arial, sans-serif; }

body {
  margin: 0;
  background: #f0f2f5;
  color: #333;
  transition: padding-left 0.3s;
}

header {
  position: fixed; top: 0; left: 0; right: 0;
  z-index: 2000;
  display: flex; align-items: center;
  background: #3485fa; color: #fff;
  padding: 10px 20px; height: 56px;
}
.hamburger { font-size: 24px; cursor: pointer; margin-right: 20px; }

.sidebar {
  position: fixed; top: 0;
  left: -260px;
  width: var(--sidebar-width);
  height: 100%;
  background: #f8f9fa;
  overflow-y: auto;
  transition: left 0.28s;
  padding: 60px 15px 15px;
  z-index: 1500;
  box-shadow: 2px 0 8px rgba(0,0,0,0.08);
}
.sidebar.open { left: 0; }

.close-btn {
  position: absolute; top: 10px; right: 10px;
  background: none; border: none; font-size: 26px; cursor: pointer; color: #333;
}

/* Topic styles */
.topic-block { margin-bottom: 12px; }
.topic-header {
  background: #fff;
  padding: 10px 12px;
  border-radius: 6px;
  font-weight: bold;
  font-size: 15px;
  color: #2a3d66;
  display: flex;
  align-items: center;
  justify-content: space-between;
  cursor: default;
}
.topic-header.has-children, .topic-header[role="button"] { cursor: pointer; }
.topic-header:focus { outline: 2px solid rgba(0,123,255,0.25); outline-offset: 2px; }

/* caret showing + / - */
.topic-header .caret::after {
  content: '+'; /* plus */
  font-weight: 700;
  font-size: 18px;
  color: #6c757d;
  transition: transform 0.15s, color 0.15s;
  display: inline-block;
}
.topic-header.active .caret::after {
  content: '-'; /* minus sign */
  color: #333;
}

/* sublist */
.topic-sublist { list-style: none; margin: 8px 0 0; padding: 0; }
.topic-sublist.collapsible { display: none; }
.topic-sublist.collapsible.open { display: block; }

/* sub-card */
.sub-card {
  display: block;
  background: #fff;
  border: 1px solid #ddd;
  border-left: 4px solid transparent;
  border-radius: 4px;
  padding: 8px 10px;
  margin: 6px 0;
  text-decoration: none;
  color: #333;
  transition: border-color 0.2s, font-weight 0.2s, background 0.15s;
}
.sub-card:hover { background: #f1f3f5; }
.sub-card.active { border-left: 4px solid #3485fa; font-weight: bold; }

/* layout */
.content-wrapper {
  margin-top: 76px;
  margin-left: 20px;
  margin-right: 20px;
  transition: margin-left 0.3s;
}
.content-wrapper.shifted {
  margin-left: calc(var(--sidebar-width) + 20px);
}
.content-section {
  background: #fff; padding: 20px; border-radius: 12px;
  box-shadow: 0 4px 12px rgba(0,0,0,0.08);
}

/* nav buttons */
.nav-buttons {
  margin-top: 30px; display: flex; justify-content: space-between;
}
.btn { padding: 10px 20px; border-radius: 8px; text-decoration: none; color: #fff; font-weight: bold; }
.prev { background-color: #6c757d; } .next { background-color: #3485fa; }
.btn:hover { opacity: 0.95; }
</style>
</head>
<body>
<header>
  <span class="hamburger" onclick="toggleMenu()" aria-hidden="true">&#9776;</span>
  <h1 style="margin:0;font-size:20px;">{$safeTitle}</h1>
</header>

{$menuHtml}

<div class="content-wrapper">
  <div class="content-section">{$body}</div>
  <div class="nav-buttons">
    {$prevHtml}
    {$nextHtml}
  </div>
</div>

<script>
(function() {
  const SIDEBAR_KEY = 'sidebarOpen';
  const TOPIC_KEY = 'topicStates'; // store open/closed map for topics
  const sidebar = document.getElementById('sidebar');
  const content = document.querySelector('.content-wrapper');
  const closeBtn = document.getElementById('closeSidebar');

  function setSidebar(open, save=true) {
    if (open) {
      sidebar.classList.add('open');
      content.classList.add('shifted');
    } else {
      sidebar.classList.remove('open');
      content.classList.remove('shifted');
    }
    if (save) localStorage.setItem(SIDEBAR_KEY, open ? '1' : '0');
  }

  window.toggleMenu = function() {
    setSidebar(!sidebar.classList.contains('open'));
  };

  document.addEventListener('DOMContentLoaded', () => {
    // restore sidebar open state
    if (localStorage.getItem(SIDEBAR_KEY) === '1') setSidebar(true, false);

    // restore topic open/closed states
    const saved = JSON.parse(localStorage.getItem(TOPIC_KEY) || '{}');

    document.querySelectorAll('.topic-header[data-toggle]').forEach(header => {
      const id = header.dataset.toggle;
      const list = document.getElementById(id);
      if (!list) return;

      // If localStorage has explicit state, apply it. Otherwise keep server-rendered state.
      if (saved.hasOwnProperty(id)) {
        const open = !!saved[id];
        list.classList.toggle('open', open);
        header.classList.toggle('active', open);
        header.setAttribute('aria-expanded', open ? 'true' : 'false');
      }

      // Toggle on click
      header.addEventListener('click', () => {
        const open = list.classList.toggle('open');
        header.classList.toggle('active', open);
        header.setAttribute('aria-expanded', open ? 'true' : 'false');
        saved[id] = open ? 1 : 0;
        localStorage.setItem(TOPIC_KEY, JSON.stringify(saved));
      });

      // Keyboard access (Enter / Space)
      header.addEventListener('keydown', (ev) => {
        if (ev.key === 'Enter' || ev.key === ' ') {
          ev.preventDefault();
          header.click();
        }
      });
    });

    // keep sidebar open after clicking a link (UX choice)
    document.querySelectorAll('#sidebar a').forEach(a => {
      a.addEventListener('click', () => localStorage.setItem(SIDEBAR_KEY, '1'));
    });
  });

  if (closeBtn) closeBtn.addEventListener('click', () => setSidebar(false));
})();
</script>
</body>
</html>
HTML;
  }my