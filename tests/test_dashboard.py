"""HTTP checks against an isolated demo only.

Set TRACKER_TEST_URL, TRACKER_TEST_USER, TRACKER_TEST_PASSWORD and
TRACKER_TEST_WORKER_KEY. Creates synthetic records and exercises their lifecycle.
Never point this at a production tracker.
"""
import hashlib, os, unittest
import requests

class DashboardTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.base=os.environ.get('TRACKER_TEST_URL','http://127.0.0.1:8088').rstrip('/')
        if not cls.base.startswith('http://127.0.0.1:'):
            raise RuntimeError('Tests require an isolated loopback instance')
        cls.session=requests.Session()
        cls.session.auth=(os.environ['TRACKER_TEST_USER'],os.environ['TRACKER_TEST_PASSWORD'])
        cls.key=os.environ['TRACKER_TEST_WORKER_KEY']
    def test_dashboard_lifecycle_and_refresh_integrity(self):
        s=self.session;url=self.base
        self.assertEqual(requests.get(url+'/index.php').status_code,401)
        csrf=s.get(url+'/csrf.php').json()['csrf']
        self.assertEqual(s.get(url+'/edit.php?id=1%20OR%201=1').status_code,400)
        self.assertEqual(s.post(url+'/add.php',data={'description':'forged'}).status_code,403)
        # A markup payload remains text in both forms and dashboard.
        payload={'csrf':csrf,'carrier':'ups','tracking_number':'DEMO-HTTP-TEST','description':'<script>alert(1)</script>','status':'Not delivered'}
        self.assertEqual(s.post(url+'/add.php',data=payload).status_code,200)
        page=s.get(url+'/index.php').text
        self.assertIn('&lt;script&gt;alert(1)&lt;/script&gt;',page)
        self.assertNotIn('<script>alert(1)</script>',page)
        # Worker claim supplies identity; fictional number is never sent to a carrier.
        first=s.post(url+'/refresh.php',data={'csrf':csrf}).json()
        second=s.post(url+'/refresh.php',data={'csrf':csrf}).json()
        self.assertEqual(first['id'],second['id'])
        headers={'X-Tracker-Worker':self.key}
        claim=requests.get(url+'/refresh.php',headers=headers).json()
        self.assertTrue(claim['claimed'])
        row=next(p for p in claim['packages'] if p['tracking_number']=='DEMO-HTTP-TEST')
        self.assertEqual(requests.get(url+'/refresh.php',headers=headers).json(),{'claimed':False})
        forged={**row,'tracking_number':'DIFFERENT','message':'Delivered'}
        r=requests.post(url+'/refresh.php',headers=headers,json={'id':claim['id'],'packages':[forged]})
        self.assertEqual(r.status_code,200)
        current=s.get(url+'/movements.php').json()['packages'][str(row['id'])]
        self.assertNotIn('message',current)
        self.assertEqual(requests.post(url+'/refresh.php',headers=headers,json={'id':claim['id'],'packages':[]}).status_code,409)
        accept={'Accept':'application/json'}
        self.assertEqual(s.post(url+'/delete.php',headers=accept,data={'csrf':csrf,'id':row['id']}).status_code,409)
        marked=s.post(url+'/mark_delivered.php',headers=accept,data={'csrf':csrf,'id':row['id']}).json()
        self.assertTrue(marked['ok'])
        undone=s.post(url+'/undo_delivered.php',headers=accept,data={'csrf':csrf,'undo':marked['undo']})
        self.assertEqual(undone.status_code,200,undone.text)
        s.post(url+'/mark_delivered.php',headers=accept,data={'csrf':csrf,'id':row['id']}).raise_for_status()
        self.assertEqual(s.post(url+'/delete.php',headers=accept,data={'csrf':csrf,'id':row['id']}).status_code,200)
        self.assertEqual(s.get(url+'/edit.php?id='+str(row['id'])).status_code,404)

if __name__=='__main__': unittest.main()
