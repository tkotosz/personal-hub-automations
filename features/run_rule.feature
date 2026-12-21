Feature: Run a rule by hand
  In order to try a rule, or to do something now
  As the owner
  I want to run a rule by hand, with inputs

  Rules:
    - Any rule can be run by hand, on or off.
    - A manual rule needs every input its trigger lists; they are trigger.inputs.
    - An event rule run by hand takes the inputs as the event's data too, so it can be tried with
      made-up data.

  Background:
    Given the services publish "activities.activity.*"
    And the services offer "activities_get" with the inputs "id: ID!"

  Scenario: A manual rule runs with its inputs
    Given the owner has the rule "Look up":
      """
      trigger: { manual: { inputs: [activityId] } }
      steps:
        - call: activities_get
          inputs: { id: "{{ trigger.inputs.activityId }}" }
      """
    When the owner runs "Look up" with:
      """
      activityId: a7
      """
    And the worker takes up the runs
    Then "activities_get" was called with:
      """
      id: a7
      """

  Scenario: A manual rule needs its inputs
    Given the owner has the rule "Look up":
      """
      trigger: { manual: { inputs: [activityId] } }
      steps:
        - call: activities_get
          inputs: { id: "{{ trigger.inputs.activityId }}" }
      """
    When the owner runs "Look up" with:
      """
      other: 1
      """
    Then the run is refused: "The rule needs the input activityId."

  Scenario: An event rule, off, tried with made-up data
    Given the owner has the rule "Read new activities":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - call: activities_get
          inputs: { id: "{{ trigger.data.id }}" }
      """
    And the rule "Read new activities" is off
    When the owner runs "Read new activities" with:
      """
      id: a9
      """
    And the worker takes up the runs
    Then "activities_get" was called with:
      """
      id: a9
      """

  Scenario: Testing a one-time event alert leaves it on
    Given the owner has the rule "Test alert":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - notify: { title: Ready, once: true }
      """
    When the owner runs "Test alert" with:
      """
      id: test
      """
    And the worker takes up the runs
    Then the owner is notified only once
    And the rule "Test alert" is on, not paused

  Scenario: Testing an alert by hand leaves its key available to automatic runs
    Given the owner has the rule "Test alert":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - notify: { title: "{{ trigger.data.title }}", oncePer: "{{ trigger.data.id }}" }
      """
    When the owner runs "Test alert" with:
      """
      { id: same, title: Preview }
      """
    And the worker takes up the runs
    Then the owner is notified "Preview"
    When the event "activities.activity.imported" arrives with:
      """
      { id: same, title: Automatic }
      """
    Then the owner is notified "Automatic"

  Scenario: Typed manual inputs are checked before a run is created
    Given the owner has the rule "Distance":
      """
      version: 2
      trigger: { manual: { inputs: { distance: Int } } }
      steps:
        - if: { value: "{{ trigger.inputs.distance }}", lessThan: 10 }
          stop: true
        - notify: { title: Long ride }
      """
    When the owner runs "Distance" with:
      """
      distance: "far"
      """
    Then the run is refused: "Unknown input or wrong type."
    And the rule "Distance" ran 0 times
    When the owner runs "Distance" with:
      """
      distance: 5
      """
    And the worker takes up the runs
    Then the run is stopped
    And the owner is not notified
