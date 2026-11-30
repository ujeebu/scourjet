<?php
namespace Taphra;

/*

Taphra (https://github.com/taphra/taphra)

*/
class Html extends TaphraObject {
  
  const DOCTYPE_HTML5                   = 'html';
  const DOCTYPE_HTML_4_01_STRICT        = 'HTML PUBLIC "-//W3C//DTD HTML 4.01//EN" "http://www.w3.org/TR/html4/strict.dtd"';
  const DOCTYPE_HTML_4_01_TRANSITIONAL  = 'HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN" "http://www.w3.org/TR/html4/loose.dtd"';
  const DOCTYPE_HTML_4_01_FRAMESET      = 'HTML PUBLIC "-//W3C//DTD HTML 4.01 Frameset//EN" "http://www.w3.org/TR/html4/frameset.dtd"';
  const DOCTYPE_XHTML_1_0_STRICT        = 'html PUBLIC "-//W3C//DTD XHTML 1.0 Strict//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-strict.dtd"';
  const DOCTYPE_XHTML_1_0_TRANSITIONAL  = 'html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd"';
  const DOCTYPE_XHTML_1_0_FRAMESET      = 'html PUBLIC "-//W3C//DTD XHTML 1.0 Frameset//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-frameset.dtd"';
  const DOCTYPE_XHTML_1_1               = 'html PUBLIC "-//W3C//DTD XHTML 1.1//EN" "http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd"';
  
  const CHARSET_UTF8                    = "UTF-8";
  
  const LANG_EN_US                      = "en-US";
  
  
  /**
   * Converts Html class setting to its PHP equivalent 
   * flag.
   * 
   * @param mixed $const 
   * @return string
   */
  static function const2PHPFlag($const) {
    switch($const) {
      case self::DOCTYPE_HTML_4_01_STRICT       : 
      case self::DOCTYPE_HTML_4_01_TRANSITIONAL : 
      case self::DOCTYPE_HTML_4_01_FRAMESET     : return ENT_HTML401;
      case self::DOCTYPE_XHTML_1_0_STRICT       : 
      case self::DOCTYPE_XHTML_1_0_TRANSITIONAL : 
      case self::DOCTYPE_XHTML_1_0_FRAMESET     : 
      case self::DOCTYPE_XHTML_1_1              : return ENT_XHTML;
      case self::DOCTYPE_HTML5                  : return ENT_HTML5;
    }
    
    return $const;
  }

}
