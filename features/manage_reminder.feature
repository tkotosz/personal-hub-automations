Feature: One reminder per obligation

  Scenario: A deadline warns in stages, coalesces downtime and keeps its next year after Done
    Given it is "2027-02-28T07:00:00Z"
    And the reminder is:
      """
      title: Insurance
      type: deadline
      date: "2027-03-15"
      repeat: "15 3 *"
      """
    Then its next alert is "2027-03-01T08:00:00.000Z"
    When 15 days pass
    Then the owner is notified only once
    And its next alert is "2027-03-15T08:00:00.000Z"
    When 11 hours pass
    Then its next alert is "2027-03-16T08:00:00.000Z"
    When I finish this occurrence
    Then its next alert is "2028-03-01T08:00:00.000Z"
    And finishing the earlier occurrence is refused

  Scenario: A snooze replaces warnings, then sticky repeats only by push
    Given it is "2027-03-15T07:00:00Z"
    And the reminder is:
      """
      title: Call dentist
      date: "2027-03-15"
      time: "09:00"
      sticky: true
      channels: both
      """
    When I snooze it until "2027-03-15T10:00:00Z"
    And 2 hours pass
    Then the owner is not notified
    When 1 hours pass
    Then the last reminder requests "both"
    When 1 hours pass
    Then the last reminder requests "push"
    When I finish this occurrence
    Then it has no next alert

  Scenario: A birthday has one agenda row despite the early warning
    Given it is "2027-03-10T07:00:00Z"
    And the reminder is:
      """
      title: Birthday
      type: event
      date: "2027-03-15"
      repeat: "15 3 *"
      ageFrom: 2000
      """
    When 49 hours pass
    Then the owner is notified "Birthday": "2027-03-15 · age 27"
    And the agenda for March has 1 entries

  Scenario: An invoice event replay creates one linked obligation
    Given it is "2027-03-01T07:00:00Z"
    And the services publish "invoice.bill.received"
    And the owner has the rule "Follow up":
      """
      trigger: { event: invoice.bill.received }
      steps:
        - reminder:
            key: "{{ trigger.data.id }}"
            title: Follow up
            date: "{{ trigger.data.date }}"
            link: "/bills?id={{ trigger.data.id }}"
      """
    When the event "invoice.bill.received" arrives with:
      """
      id: invoice1
      date: "2027-03-12"
      """
    And the event "invoice.bill.received" arrives again
    Then the agenda for March has 1 entries

  Scenario: A service replay or date change cannot reopen a finished warranty
    Given it is "2027-03-01T07:00:00Z"
    When inventory sends revision 1 due "2027-03-10"
    And I snooze it until "2027-03-11T09:00:00Z"
    And inventory sends revision 1 due "2027-03-10"
    Then its next alert is "2027-03-11T09:00:00.000Z"
    When I finish this occurrence
    And inventory sends revision 2 due "2027-03-13"
    Then it has no next alert
    And the previous inventory version is refused
    When inventory explicitly starts another warranty
    Then its next alert is "2027-03-20T08:00:00.000Z"
    When inventory withdraws the warranty
    Then it has no next alert

  Scenario: A sticky reminder's first alert replaces the earlier ones and can be finished from its Done button
    Given it is "2027-03-15T08:00:00Z"
    And the reminder is:
      """
      title: Call dentist
      date: "2027-03-15"
      time: "09:00"
      sticky: true
      """
    When 1 hours pass
    Then the last reminder replaces the earlier alerts of the same reminder
    And the last reminder is sticky
    And the last reminder is not silent
    And the last reminder opens the reminder's own page
    And the last reminder has the buttons "Done" and "Snooze 1d"
    And the "Snooze 1d" button snoozes for "1d"
    When I press Done on the last reminder
    Then the reminder is finished

  Scenario: The hourly repeat of a sticky reminder is silent and expires within the hour
    Given it is "2027-03-15T08:00:00Z"
    And the reminder is:
      """
      title: Call dentist
      date: "2027-03-15"
      time: "09:00"
      sticky: true
      """
    When 1 hours pass
    And 1 hours pass
    Then the last reminder is sticky
    And the last reminder is silent
    And the last reminder expires at "2027-03-15T11:00:00Z"
    When I press Done on the last reminder
    Then the reminder is finished

  Scenario: A reminder that is not sticky asks for nothing sticky
    Given it is "2027-03-15T08:00:00Z"
    And the reminder is:
      """
      title: Water the plants
      date: "2027-03-15"
      time: "09:00"
      """
    When 1 hours pass
    Then the last reminder is not sticky
    And the last reminder is not silent

  Scenario: A reminder with its own link opens it, and its Snooze button names its own length
    Given it is "2027-03-15T08:00:00Z"
    And the reminder is:
      """
      title: Lunch
      date: "2027-03-15"
      time: "09:00"
      link: "/bills?id=lunch"
      snooze: 1h
      """
    When 1 hours pass
    Then the last reminder opens "/bills?id=lunch"
    And the last reminder has the buttons "Done" and "Snooze 1h"
    And the "Snooze 1h" button snoozes for "1h"

  Scenario: Changing only the snooze length does not plan the alerts again
    Given it is "2027-03-15T08:00:00Z"
    And the reminder is:
      """
      title: Call dentist
      date: "2027-03-15"
      time: "09:00"
      sticky: true
      """
    When 1 hours pass
    Then its next alert is "2027-03-15T10:00:00.000Z"
    When I change only its snooze to "15m"
    Then its next alert is "2027-03-15T10:00:00.000Z"
