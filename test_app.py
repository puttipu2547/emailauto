import unittest
from unittest.mock import patch
import app


class ReplyRules(unittest.TestCase):
    def message(self, text, headers=None):
        return {'subject': text, 'preview': '', 'headers': headers or {}}

    def test_approved_answer_only(self):
        rows = [{'title': 'เอกสาร', 'keywords': 'เอกสาร,documents', 'answer': 'ใช้รายการตามประกาศ', 'approved': False}]
        with patch.object(app, 'knowledge', return_value=rows):
            self.assertFalse(app.suggest(self.message('เอกสาร'))['matched'])
            rows[0]['approved'] = True
            self.assertIn('ใช้รายการตามประกาศ', app.suggest(self.message('เอกสาร'))['text'])

    def test_personal_status_and_automated_mail_escalate(self):
        for m in [self.message('สถานะใบสมัคร'), self.message('เอกสาร', {'auto-submitted': 'auto-replied'})]:
            self.assertFalse(app.suggest(m)['matched'])

    def test_ambiguous_topics_escalate(self):
        row = {'title': 'เอกสาร', 'keywords': 'เอกสาร', 'answer': 'รายละเอียด', 'approved': True}
        with patch.object(app, 'knowledge', return_value=[row, row]):
            self.assertFalse(app.suggest(self.message('เอกสาร'))['matched'])

    def test_no_duplicate_draft_after_ambiguous_network_failure(self):
        app.CREATED.clear()
        with patch.object(app, 'remote', side_effect=TimeoutError), patch.object(app, 'PROVIDER', 'microsoft'):
            with self.assertRaises(TimeoutError):
                app.draft({'id': 'sample'}, 'reply')
            with self.assertRaises(ValueError):
                app.draft({'id': 'sample'}, 'reply')
        app.CREATED.clear()


if __name__ == '__main__':
    unittest.main()
