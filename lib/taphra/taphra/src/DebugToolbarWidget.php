<?php
namespace Taphra;

/*
MIT License (http://www.opensource.org/licenses/mit-license.php)

--
Taphra (https://github.com/taphra/taphra)

Permission is hereby granted, free of charge, to any person obtaining a
copy of this software and associated documentation files (the "Software"),
to deal in the Software without restriction, including without limitation
the rights to use, copy, modify, merge, publish, distribute, sublicense,
and/or sell copies of the Software, and to permit persons to whom the
Software is furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in
all copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING
FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER
DEALINGS IN THE SOFTWARE.

*/

/**
 * DebugToolbar is a widget that sits in a Taphra view when Debug is ON and
 * lets you monitor the following:
 * . Amount of memory consumed by action
 * . Application Debug Messages
 * . Database Operations and time taken to finish
 *   including the ones happening asynchronously
 * . Time taken to render a page
 * . Marks cached and non-cached fragments
 * . Time taken to render page
 * . Backtrace when exceptions happen
 *
 */
class DebugToolbarWidget extends Widget {
  
  /** No-op: the toolbar has no work to do after its template renders. */
  public function afterRender(): void {}

  /** No-op: the toolbar has no work to do before its template renders. */
  public function beforeRender(): void {}
}
