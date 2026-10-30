"""Guard against false delivered statuses, wrong packages and blocked pages."""
import unittest
from unittest.mock import Mock, patch
from package_script_updater import parse_visible, parse_observation, Unavailable, observe, CDP


class CarrierParsingTests(unittest.TestCase):
    def test_fedex_active_label_ignores_future_delivered(self):
        value={'text':'123456789012\nCurrently in Wood Dale, IL\nLabel created\nOn the way\nOut for delivery\nDelivered', 'fedex_current':['Label created']}
        result=parse_observation('fedex','123456789012',value)
        self.assertEqual(result['message'],'Label created - carrier has not received the package')
        self.assertEqual(result['location'],'Wood Dale, IL')

    def test_ups_dropoff_active_not_completed_label_created(self):
        value={'text':'1Z123456789\nLabel Created\ncompleted\nDropped off at UPS Access Point by Customer\nactive\nDelivered\ninactive','ups_current':['Dropped off at UPS Access Point by Customer']}
        self.assertEqual(parse_observation('ups','1Z123456789',value)['message'],'Dropped off at UPS Access Point by customer')

    def test_unknown_active_status_never_falls_back_to_old_milestone(self):
        with self.assertRaises(Unavailable):
            parse_observation('fedex','123456789012',{'text':'123456789012\nLabel created','fedex_current':['New unmapped status']})

    def test_active_status_still_requires_matching_number_and_no_challenge(self):
        for text in ['999999999999\nDelivered','123456789012\nVerify you are human\nDelivered']:
            with self.assertRaises(Unavailable):
                parse_observation('fedex','123456789012',{'text':text,'fedex_current':['Delivered']})

    def test_conflicting_active_labels_fail_closed(self):
        with self.assertRaises(Unavailable):
            parse_observation('fedex','123456789012',{'text':'123456789012','fedex_current':['Delivered','Label created']})

    def test_responsive_duplicates_are_one_current_status(self):
        value={'text':'123456789012','fedex_current':['On the way','On the way']}
        self.assertEqual(parse_observation('fedex','123456789012',value)['message'],'On the way')
    def test_ups_does_not_read_inactive_delivered_step(self):
        text = 'Tracking Details\n1Z123456789\nLabel Created\nLatest Update\nEstimated delivery date will be available when UPS receives the package.\nDelivery\ninactive\nOut for Delivery\ninactive\nOn the Way\ninactive\nLabel Created\nactive'
        result = parse_visible('ups', '1Z123456789', text)
        self.assertEqual(result['message'], 'Label created - carrier has not received the package')
        self.assertEqual(result['estimated_delivery'], '')

    def test_fedex_visible_current_city(self):
        result = parse_visible('fedex', '123456789012', '#\n123456789012\nCurrently in Azusa, CA\nLabel created\nLoading complete.')
        self.assertEqual(result['location'], 'Azusa, CA')
        self.assertEqual(result['scan_time'], '')

    def test_wrong_tracking_number_rejected(self):
        with self.assertRaises(Unavailable):
            parse_visible('fedex', '123456789012', '999999999999\nDelivered')

    def test_challenge_not_a_shipping_update(self):
        with self.assertRaises(Unavailable):
            parse_visible('fedex', '123456789012', '123456789012\nVerify you are human\nDelivered')

    def test_unscoped_multiple_statuses_fail_closed(self):
        with self.assertRaises(Unavailable):
            parse_visible('fedex', '123456789012', '123456789012\nDelivered\nLabel created')

    def test_ups_requires_current_status_section(self):
        with self.assertRaises(Unavailable):
            parse_visible('ups', '1Z123456789', '1Z123456789\nDelivered\ninactive')

    def test_no_number_echo_alone_is_not_success(self):
        with self.assertRaises(Unavailable):
            parse_visible('usps', '9400111122223333', '9400111122223333\nLoading')

    @patch('package_script_updater.requests.get')
    @patch('package_script_updater.websocket.create_connection')
    @patch('package_script_updater.requests.put')
    def test_page_protocol_failure_closes_only_owned_tab(self, create, connect, close):
        create.return_value.json.return_value = {'id': 'owned-tab', 'webSocketDebuggerUrl': 'ws://localhost/owned'}
        socket = Mock()
        socket.recv.return_value = '{"id":1,"error":{"message":"Unavailable"}}'
        connect.return_value = socket
        result = observe({'id': 'test', 'carrier': 'fedex', 'tracking_number': '123456789012'})
        self.assertTrue(result['error'])
        self.assertNotIn('message', result)
        socket.close.assert_called_once()
        close.assert_called_once_with(CDP + '/json/close/owned-tab', timeout=5)
        commands = [__import__('json').loads(c.args[0])['method'] for c in socket.send.call_args_list]
        self.assertEqual(commands, ['Page.navigate'])


if __name__ == '__main__':
    unittest.main()
