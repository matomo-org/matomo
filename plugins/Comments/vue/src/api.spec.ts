/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

vi.mock('CoreHome', () => ({ AjaxHelper: {} }));

import { errorMessage, errorText } from './api';

describe('Comments/api errorText', () => {
  it('drops the development backtrace and decodes the escaping, as text', () => {
    const message = "You've posted a lot of comments. #0 /plugins/Comments/CommentService.php(229): "
      + 'Piwik\\Plugins\\Comments\\RateLimit-&gt;check(&#039;qa&#039;) #1 {main}';

    expect(errorText(new Error(message))).toBe("You've posted a lot of comments.");
    expect(errorText(new Error('Use &lt;b&gt; &amp; co'))).toBe('Use <b> & co');
  });

  it('keeps the escaped message for notifications, which render HTML', () => {
    expect(errorMessage(new Error('Use &lt;b&gt;'))).toBe('Use &lt;b&gt;');
  });
});
